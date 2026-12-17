<?php

namespace Tests\Feature;

use App\Mail\PasswordChangedMail;
use App\Mail\PasswordResetCodeMail;
use App\Models\PasswordResetCode;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const FORGOT = '/api/v1/auth/password/forgot';

    private const VERIFY = '/api/v1/auth/password/verify-code';

    private const RESET = '/api/v1/auth/password/reset';

    private const EMAIL = 'sara@example.com';

    private const OLD_PASSWORD = 'oldPass123';

    private const NEW_PASSWORD = 'newPass456';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Sleep::fake(); // the forgot endpoint pads its response time; tests don't need to wait for it
        $this->freezeSecond();
    }

    // ---------------------------------------------------------------- forgot

    public function test_forgot_with_a_registered_email_queues_one_mail_and_stores_only_a_hash_of_the_code(): void
    {
        $user = $this->makeUser();

        $this->postJson(self::FORGOT, ['email' => self::EMAIL])
            ->assertOk()
            ->assertExactJson([
                'message'    => 'إذا كان الإيميل مسجّل عندنا، بيوصلك رمز من 6 أرقام.',
                'expires_in' => 600,
            ]);

        Mail::assertQueued(PasswordResetCodeMail::class, 1);
        Mail::assertQueued(PasswordResetCodeMail::class, fn (PasswordResetCodeMail $mail) => $mail->hasTo(self::EMAIL));

        $code = Mail::queued(PasswordResetCodeMail::class)->first()->code;
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $code);

        $row = PasswordResetCode::sole();
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame(self::EMAIL, $row->email);
        $this->assertSame(0, $row->attempts);
        $this->assertTrue($row->expires_at->equalTo(now()->addMinutes(10)));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $row->code_hash);
        $this->assertTrue(hash_equals(PasswordResetCode::hashCode(self::EMAIL, $code), $row->code_hash));
        $this->assertNotContains($code, array_map('strval', $row->getAttributes()), 'the plain code must not be stored');
    }

    public function test_forgot_with_an_unknown_email_returns_the_same_response_and_sends_nothing(): void
    {
        $this->makeUser();

        $known = $this->postJson(self::FORGOT, ['email' => self::EMAIL])->assertOk();
        Mail::assertQueued(PasswordResetCodeMail::class, 1);

        $unknown = $this->postJson(self::FORGOT, ['email' => 'nobody@example.com'])->assertOk();

        $this->assertSame($known->json(), $unknown->json());
        Mail::assertQueued(PasswordResetCodeMail::class, 1); // still only the one for the registered address
        Mail::assertNotQueued(PasswordResetCodeMail::class, fn (PasswordResetCodeMail $mail) => $mail->hasTo('nobody@example.com'));
        Mail::assertNothingSent();
        $this->assertSame(0, PasswordResetCode::where('email', 'nobody@example.com')->count());
    }

    public function test_forgot_matches_the_email_like_login_does_ignoring_case_and_spaces(): void
    {
        $this->makeUser();

        $this->postJson(self::FORGOT, ['email' => '  SARA@Example.com '])->assertOk();

        Mail::assertQueued(PasswordResetCodeMail::class, fn (PasswordResetCodeMail $mail) => $mail->hasTo(self::EMAIL));
        $this->assertSame(self::EMAIL, PasswordResetCode::sole()->email);
    }

    public function test_forgot_rejects_an_invalid_email(): void
    {
        $this->postJson(self::FORGOT, ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        Mail::assertNothingQueued();
    }

    public function test_forgot_allows_one_request_per_minute_per_email(): void
    {
        $this->makeUser();

        $this->postJson(self::FORGOT, ['email' => self::EMAIL])->assertOk();

        $limited = $this->postJson(self::FORGOT, ['email' => 'Sara@Example.com'])
            ->assertStatus(429)
            ->assertJsonStructure(['message', 'seconds_remaining']);

        $this->assertIsInt($limited->json('seconds_remaining'));
        $this->assertGreaterThan(0, $limited->json('seconds_remaining'));
        $this->assertLessThanOrEqual(60, $limited->json('seconds_remaining'));
        Mail::assertQueued(PasswordResetCodeMail::class, 1);

        $this->travel(61)->seconds();
        $this->postJson(self::FORGOT, ['email' => self::EMAIL])->assertOk();
        Mail::assertQueued(PasswordResetCodeMail::class, 2);
    }

    public function test_forgot_allows_five_requests_per_hour_per_email(): void
    {
        $this->makeUser();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::FORGOT, ['email' => self::EMAIL])->assertOk();
            $this->travel(61)->seconds();
        }

        $this->postJson(self::FORGOT, ['email' => self::EMAIL])
            ->assertStatus(429)
            ->assertJsonStructure(['message', 'seconds_remaining']);
    }

    public function test_forgot_allows_five_requests_per_hour_per_ip(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson(self::FORGOT, ['email' => "user{$i}@example.com"])->assertOk();
        }

        $this->postJson(self::FORGOT, ['email' => 'user6@example.com'])
            ->assertStatus(429)
            ->assertJsonStructure(['message', 'seconds_remaining']);
    }

    public function test_with_a_real_queue_the_code_mail_is_queued_inside_the_timed_part_of_the_request(): void
    {
        config(['queue.default' => 'database']);
        $this->makeUser();
        $queuedWhenHandled = $this->queuedCodeMailsWhenRequestIsHandled();

        $this->postJson(self::FORGOT, ['email' => self::EMAIL])->assertOk();

        // already queued when the response was built: nothing left to run after it that only a real account would cost
        $this->assertSame(1, $queuedWhenHandled());
        Mail::assertQueued(PasswordResetCodeMail::class, 1);
    }

    public function test_without_a_worker_the_code_mail_is_sent_after_the_response(): void
    {
        config(['queue.default' => 'sync']);
        $this->makeUser();
        $queuedWhenHandled = $this->queuedCodeMailsWhenRequestIsHandled();

        $this->postJson(self::FORGOT, ['email' => self::EMAIL])->assertOk();

        $this->assertSame(0, $queuedWhenHandled()); // sending (SMTP) is deferred until the response is out
        Mail::assertQueued(PasswordResetCodeMail::class, 1);
    }

    public function test_forgot_gives_the_same_answer_when_the_mail_cannot_be_queued(): void
    {
        config(['queue.default' => 'database']);
        Exceptions::fake();
        $this->makeUser();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('queue is down'));

        $this->postJson(self::FORGOT, ['email' => self::EMAIL])
            ->assertOk()
            ->assertExactJson([
                'message'    => 'إذا كان الإيميل مسجّل عندنا، بيوصلك رمز من 6 أرقام.',
                'expires_in' => 600,
            ]);

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'queue is down');
    }

    // ---------------------------------------------------------------- verify-code

    public function test_verify_with_the_right_code_returns_a_reset_token_and_stores_only_its_hash(): void
    {
        $this->makeUser();
        $code = $this->requestCode();

        $response = $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $code])
            ->assertOk()
            ->assertJsonStructure(['message', 'reset_token', 'expires_in'])
            ->assertJsonMissingPath('code')
            ->assertJsonMissingPath('code_hash')
            ->assertJsonMissingPath('reset_token_hash');

        $token = $response->json('reset_token');
        $this->assertSame(64, strlen($token));
        $this->assertSame(900, $response->json('expires_in'));

        $row = PasswordResetCode::sole();
        $this->assertNotNull($row->used_at);
        $this->assertSame(PasswordResetCode::hashToken($token), $row->reset_token_hash);
        $this->assertNotContains($token, array_map('strval', $row->getAttributes()), 'the plain token must not be stored');
        $this->assertTrue($row->reset_token_expires_at->equalTo(now()->addMinutes(15)));
    }

    public function test_verify_accepts_arabic_indic_digits(): void
    {
        $this->makeUser();
        $code = $this->requestCode();

        $arabic = strtr($code, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩']);

        $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $arabic])
            ->assertOk()
            ->assertJsonStructure(['reset_token']);
    }

    public function test_a_wrong_code_counts_down_attempts_left(): void
    {
        $this->makeUser();
        $code = $this->requestCode();

        $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $this->wrongCode($code)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code')
            ->assertJsonPath('attempts_left', 4)
            ->assertJsonMissingPath('reset_token');

        $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $this->wrongCode($code)])
            ->assertStatus(422)
            ->assertJsonPath('attempts_left', 3);

        $this->assertSame(2, PasswordResetCode::sole()->attempts);
    }

    public function test_the_sixth_try_is_rejected_even_with_the_right_code(): void
    {
        $this->makeUser();
        $code = $this->requestCode();

        foreach ([4, 3, 2, 1, 0] as $left) {
            $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $this->wrongCode($code)])
                ->assertStatus(422)
                ->assertJsonPath('attempts_left', $left);
        }

        $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $code])
            ->assertStatus(422)
            ->assertJsonPath('attempts_left', 0)
            ->assertJsonMissingPath('reset_token');
    }

    public function test_the_right_code_still_works_on_the_fifth_try(): void
    {
        $this->makeUser();
        $code = $this->requestCode();

        for ($i = 0; $i < 4; $i++) {
            $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $this->wrongCode($code)])->assertStatus(422);
        }

        $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $code])
            ->assertOk()
            ->assertJsonStructure(['reset_token']);
    }

    public function test_an_expired_code_is_rejected(): void
    {
        $this->makeUser();
        $code = $this->requestCode();

        $this->travel(11)->minutes();

        $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $code])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code')
            ->assertJsonMissingPath('reset_token');
    }

    public function test_a_used_code_cannot_be_used_again(): void
    {
        $this->makeUser();
        $code = $this->requestCode();

        $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $code])->assertOk();

        $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $code])
            ->assertStatus(422)
            ->assertJsonMissingPath('reset_token');
    }

    public function test_requesting_a_new_code_invalidates_the_old_one(): void
    {
        $this->makeUser();
        $old = $this->requestCode();

        // two random codes can (very rarely) be equal; ask again in that case so the test means something
        do {
            $this->travel(61)->seconds();
            $new = $this->requestCode();
        } while ($new === $old);

        $this->assertSame(1, PasswordResetCode::count(), 'the old code row is deleted');

        $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $old])->assertStatus(422);
        $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $new])->assertOk();
    }

    public function test_verify_answers_an_unknown_email_exactly_like_a_wrong_code(): void
    {
        $this->makeUser();
        $code = $this->requestCode();

        $wrong = $this->postJson(self::VERIFY, ['email' => self::EMAIL, 'code' => $this->wrongCode($code)])->assertStatus(422);
        $unknown = $this->postJson(self::VERIFY, ['email' => 'nobody@example.com', 'code' => '123456'])->assertStatus(422);

        $this->assertSame($wrong->json(), $unknown->json());

        foreach ([3, 2, 1, 0, 0] as $left) {
            $this->postJson(self::VERIFY, ['email' => 'nobody@example.com', 'code' => '123456'])
                ->assertStatus(422)
                ->assertJsonPath('attempts_left', $left);
        }
    }

    public function test_verify_is_rate_limited_per_ip(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson(self::VERIFY, ['email' => "user{$i}@example.com", 'code' => '000000'])->assertStatus(422);
        }

        $this->postJson(self::VERIFY, ['email' => 'other@example.com', 'code' => '000000'])
            ->assertStatus(429)
            ->assertJsonStructure(['message', 'seconds_remaining']);
    }

    // ---------------------------------------------------------------- reset

    public function test_a_valid_token_changes_the_password(): void
    {
        Event::fake([PasswordReset::class]);
        $user = $this->makeUser();
        $token = $this->resetToken();

        $this->postJson(self::RESET, $this->resetPayload($token))
            ->assertOk()
            ->assertJsonStructure(['message'])
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('user');

        $this->postJson('/api/v1/login', ['email' => self::EMAIL, 'password' => self::NEW_PASSWORD])->assertOk();
        $this->postJson('/api/v1/login', ['email' => self::EMAIL, 'password' => self::OLD_PASSWORD])->assertStatus(422);

        Event::assertDispatched(PasswordReset::class, fn (PasswordReset $event) => $event->user->is($user));
        Mail::assertQueued(PasswordChangedMail::class, fn (PasswordChangedMail $mail) => $mail->hasTo(self::EMAIL));
        $this->assertSame(0, PasswordResetCode::count(), 'remaining reset codes are deleted');
    }

    public function test_reset_revokes_all_existing_api_tokens(): void
    {
        $user = $this->makeUser();
        $first = $user->createToken('auth_token')->plainTextToken;
        $user->createToken('auth_token');

        $this->getJson('/api/v1/me', ['Authorization' => "Bearer {$first}"])->assertOk();

        $this->postJson(self::RESET, $this->resetPayload($this->resetToken()))->assertOk();

        $this->assertSame(0, $user->tokens()->count());

        $this->app['auth']->forgetGuards(); // the guard caches the user it resolved for the earlier request
        $this->getJson('/api/v1/me', ['Authorization' => "Bearer {$first}"])->assertStatus(401);
    }

    public function test_a_reset_token_cannot_be_used_twice(): void
    {
        $this->makeUser();
        $token = $this->resetToken();

        $this->postJson(self::RESET, $this->resetPayload($token))->assertOk();

        $this->postJson(self::RESET, $this->resetPayload($token, 'another789'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('reset_token');

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, User::sole()->password));
    }

    public function test_an_expired_reset_token_is_rejected(): void
    {
        $this->makeUser();
        $token = $this->resetToken();

        $this->travel(16)->minutes();

        $this->postJson(self::RESET, $this->resetPayload($token))
            ->assertStatus(422)
            ->assertJsonValidationErrors('reset_token');

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, User::sole()->password));
    }

    public function test_weak_or_mismatched_passwords_are_rejected_without_using_up_the_token(): void
    {
        $this->makeUser();
        $token = $this->resetToken();

        foreach ([
            ['short1', 'short1'],           // under 8 characters
            ['onlyletters', 'onlyletters'], // no numbers
            ['12345678', '12345678'],       // no letters
            ['newPass456', 'newPass457'],   // confirmation doesn't match
        ] as [$password, $confirmation]) {
            $this->postJson(self::RESET, ['password_confirmation' => $confirmation] + $this->resetPayload($token, $password))
                ->assertStatus(422)
                ->assertJsonValidationErrors('password');
        }

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, User::sole()->password));

        $this->postJson(self::RESET, $this->resetPayload($token))->assertOk();
    }

    public function test_the_new_password_must_differ_from_the_current_one(): void
    {
        $this->makeUser();
        $token = $this->resetToken();

        $this->postJson(self::RESET, $this->resetPayload($token, self::OLD_PASSWORD))
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->postJson(self::RESET, $this->resetPayload($token))->assertOk();
    }

    public function test_a_reset_token_only_works_for_its_own_account(): void
    {
        $this->makeUser();
        $this->makeUser('omar@example.com');
        $token = $this->resetToken();

        $this->postJson(self::RESET, ['email' => 'omar@example.com'] + $this->resetPayload($token))
            ->assertStatus(422)
            ->assertJsonValidationErrors('reset_token');
    }

    // ---------------------------------------------------------------- the email itself

    public function test_the_code_email_is_arabic_rtl_with_the_code_and_a_plain_text_part(): void
    {
        $mail = new PasswordResetCodeMail('012345', 'سارة');

        $mail->assertHasSubject('رمز استعادة كلمة المرور – قطّة');
        $mail->assertSeeInHtml('dir="rtl"', false);
        $mail->assertSeeInHtml('#08806F', false);
        $mail->assertSeeInHtml('012345');
        $mail->assertSeeInHtml('10 دقائق');
        $mail->assertSeeInText('012345');
        $mail->assertSeeInText('هلا سارة');

        $this->assertInstanceOf(ShouldQueue::class, $mail);
        $this->assertInstanceOf(ShouldBeEncrypted::class, $mail, 'the queued payload must not hold the code in plain text');
    }

    // ---------------------------------------------------------------- helpers

    private function makeUser(string $email = self::EMAIL): User
    {
        return User::factory()->create([
            'email'    => $email,
            'password' => Hash::make(self::OLD_PASSWORD),
        ]);
    }

    // How many code mails were queued when the kernel finished handling the request (before terminate / deferred work)
    private function queuedCodeMailsWhenRequestIsHandled(): \Closure
    {
        $count = null;
        Event::listen(RequestHandled::class, function () use (&$count) {
            $count = Mail::queued(PasswordResetCodeMail::class)->count();
        });

        return function () use (&$count) {
            return $count;
        };
    }

    // Requests a code and returns the one that was emailed
    private function requestCode(string $email = self::EMAIL): string
    {
        $this->postJson(self::FORGOT, ['email' => $email])->assertOk();

        return Mail::queued(PasswordResetCodeMail::class)->last()->code;
    }

    private function resetToken(string $email = self::EMAIL): string
    {
        $code = $this->requestCode($email);

        return $this->postJson(self::VERIFY, ['email' => $email, 'code' => $code])->assertOk()->json('reset_token');
    }

    private function resetPayload(string $token, string $password = self::NEW_PASSWORD): array
    {
        return [
            'email'                 => self::EMAIL,
            'reset_token'           => $token,
            'password'              => $password,
            'password_confirmation' => $password,
        ];
    }

    private function wrongCode(string $code): string
    {
        return str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
