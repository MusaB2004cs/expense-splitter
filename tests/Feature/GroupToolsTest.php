<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** «فكّنا من الحيرة» و«مين بيجيب وش؟» */
class GroupToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $sara;
    private User $outsider;
    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner    = User::factory()->create(['name' => 'مصعب']);
        $this->sara     = User::factory()->create(['name' => 'سارة']);
        $this->outsider = User::factory()->create();
        $this->group    = Group::create(['name' => 'طلعة البر', 'created_by' => $this->owner->id]);
        $this->group->members()->attach([$this->owner->id, $this->sara->id]);
    }

    private function url(string $path = ''): string
    {
        return "/api/v1/groups/{$this->group->id}{$path}";
    }

    private function makePoll(array $options = ['البيك', 'شاورما', 'برقر']): array
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson($this->url('/polls'), ['title' => 'وش نتعشى؟', 'options' => $options])
            ->assertCreated()
            ->json();
    }

    /* ---------------- Polls ---------------- */

    public function test_members_create_polls_add_options_and_vote(): void
    {
        $poll = $this->makePoll();
        $this->assertCount(3, $poll['options']);
        $this->assertFalse($poll['closed']);
        $this->assertTrue($poll['can_manage']);

        Sanctum::actingAs($this->sara);
        $poll = $this->postJson($this->url("/polls/{$poll['id']}/options"), ['label' => 'مندي'])
            ->assertCreated()->json();
        $this->assertCount(4, $poll['options']);
        $this->assertFalse($poll['can_manage']);

        $this->postJson($this->url("/polls/{$poll['id']}/options"), ['label' => 'مَندي'])->assertCreated();
        $this->postJson($this->url("/polls/{$poll['id']}/options"), ['label' => 'البيك'])
            ->assertStatus(422)->assertJson(['code' => 'duplicate_option']);

        $mandi = $poll['options'][3]['id'];
        $poll = $this->postJson($this->url("/polls/{$poll['id']}/vote"), ['option_id' => $mandi])->assertOk()->json();
        $this->assertSame($mandi, $poll['my_vote_option_id']);
        $this->assertSame(1, $poll['total_votes']);
        $this->assertSame('سارة', $poll['options'][3]['voters'][0]['name']);

        // تغيير الصوت ثم سحبه
        $first = $poll['options'][0]['id'];
        $poll = $this->postJson($this->url("/polls/{$poll['id']}/vote"), ['option_id' => $first])->json();
        $this->assertSame($first, $poll['my_vote_option_id']);
        $this->assertSame(1, $poll['total_votes']);
        $poll = $this->postJson($this->url("/polls/{$poll['id']}/vote"), ['option_id' => $first])->json();
        $this->assertNull($poll['my_vote_option_id']);
        $this->assertSame(0, $poll['total_votes']);

        $this->getJson($this->url('/polls'))->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_poll_validation_and_access(): void
    {
        Sanctum::actingAs($this->owner);
        $this->postJson($this->url('/polls'), ['title' => 'x', 'options' => ['واحد']])->assertStatus(422);
        $this->postJson($this->url('/polls'), ['title' => 'x', 'options' => ['أ', 'أ']])->assertStatus(422);

        $poll = $this->makePoll();
        Sanctum::actingAs($this->outsider);
        $this->getJson($this->url('/polls'))->assertForbidden();
        $this->postJson($this->url("/polls/{$poll['id']}/vote"), ['option_id' => $poll['options'][0]['id']])->assertForbidden();

        // تصويت من قطّة ثانية → 404
        $other = Group::create(['name' => 'ثانية', 'created_by' => $this->outsider->id]);
        $other->members()->attach($this->outsider->id);
        $this->postJson("/api/v1/groups/{$other->id}/polls/{$poll['id']}/close")->assertNotFound();

        // خيار من تصويت ثاني
        Sanctum::actingAs($this->owner);
        $second = $this->makePoll(['أ', 'ب']);
        $this->postJson($this->url("/polls/{$poll['id']}/vote"), ['option_id' => $second['options'][0]['id']])
            ->assertStatus(422)->assertJson(['code' => 'invalid_option']);
    }

    public function test_close_with_a_clear_winner(): void
    {
        $poll = $this->makePoll();
        $a = $poll['options'][0]['id'];
        $this->postJson($this->url("/polls/{$poll['id']}/vote"), ['option_id' => $a]);
        Sanctum::actingAs($this->sara);
        $this->postJson($this->url("/polls/{$poll['id']}/vote"), ['option_id' => $a]);

        // سارة مو صاحبة التصويت ولا القطّة
        $this->postJson($this->url("/polls/{$poll['id']}/close"))->assertForbidden();

        Sanctum::actingAs($this->owner);
        $poll = $this->postJson($this->url("/polls/{$poll['id']}/close"))->assertOk()->json();
        $this->assertTrue($poll['closed']);
        $this->assertSame($a, $poll['winner_option_id']);
        $this->assertSame([], $poll['tied_option_ids']);
        $this->assertFalse($poll['decided_by_draw']);

        $this->postJson($this->url("/polls/{$poll['id']}/vote"), ['option_id' => $a])
            ->assertStatus(422)->assertJson(['code' => 'poll_closed']);
        $this->postJson($this->url("/polls/{$poll['id']}/options"), ['label' => 'جديد'])
            ->assertStatus(422)->assertJson(['code' => 'poll_closed']);
        $this->postJson($this->url("/polls/{$poll['id']}/draw"))
            ->assertStatus(422)->assertJson(['code' => 'already_decided']);
    }

    public function test_tie_stays_open_for_a_draw_that_picks_among_the_tied_options(): void
    {
        $poll = $this->makePoll();
        [$a, $b, $c] = array_column($poll['options'], 'id');
        $this->postJson($this->url("/polls/{$poll['id']}/vote"), ['option_id' => $a]);
        Sanctum::actingAs($this->sara);
        $this->postJson($this->url("/polls/{$poll['id']}/vote"), ['option_id' => $b]);

        Sanctum::actingAs($this->owner);
        $poll = $this->postJson($this->url("/polls/{$poll['id']}/close"))->assertOk()->json();
        $this->assertTrue($poll['closed']);
        $this->assertNull($poll['winner_option_id']);
        $this->assertEqualsCanonicalizing([$a, $b], $poll['tied_option_ids']);

        $poll = $this->postJson($this->url("/polls/{$poll['id']}/draw"))->assertOk()->json();
        $this->assertContains($poll['winner_option_id'], [$a, $b]);
        $this->assertNotSame($c, $poll['winner_option_id']);
        $this->assertTrue($poll['decided_by_draw']);
    }

    public function test_draw_on_an_open_poll_without_votes_picks_any_option_and_closes_it(): void
    {
        $poll = $this->makePoll(['أ', 'ب']);
        $this->assertCount(2, $poll['tied_option_ids']);

        $poll = $this->postJson($this->url("/polls/{$poll['id']}/draw"))->assertOk()->json();
        $this->assertTrue($poll['closed']);
        $this->assertContains($poll['winner_option_id'], array_column($poll['options'], 'id'));
    }

    public function test_draw_is_refused_when_one_option_leads(): void
    {
        $poll = $this->makePoll();
        $this->postJson($this->url("/polls/{$poll['id']}/vote"), ['option_id' => $poll['options'][1]['id']]);
        $this->postJson($this->url("/polls/{$poll['id']}/draw"))->assertStatus(422)->assertJson(['code' => 'no_tie']);
    }

    public function test_winner_becomes_an_expense_split_equally_once(): void
    {
        $poll = $this->makePoll();
        $this->postJson($this->url("/polls/{$poll['id']}/expense"), ['amount' => 90, 'paid_by' => $this->sara->id])
            ->assertStatus(422)->assertJson(['code' => 'no_winner']);

        $this->postJson($this->url("/polls/{$poll['id']}/vote"), ['option_id' => $poll['options'][2]['id']]);
        $this->postJson($this->url("/polls/{$poll['id']}/close"));

        // اللي دفع لازم يكون عضو: يرجع رد ExpenseController نفسه
        $this->postJson($this->url("/polls/{$poll['id']}/expense"), ['amount' => 90, 'paid_by' => $this->outsider->id])
            ->assertStatus(422);
        $this->assertSame(0, Expense::count());

        Sanctum::actingAs($this->sara); // أي عضو يقدر يحوّلها
        $poll = $this->postJson($this->url("/polls/{$poll['id']}/expense"), ['amount' => 90, 'paid_by' => $this->sara->id])
            ->assertCreated()->json();

        $expense = Expense::with('shares')->findOrFail($poll['expense_id']);
        $this->assertSame('وش نتعشى؟ — برقر', $expense->description);
        $this->assertEquals(90, $expense->amount);
        $this->assertSame($this->sara->id, (int) $expense->paid_by);
        $this->assertEqualsCanonicalizing([45.0, 45.0], $expense->shares->pluck('share_amount')->map(fn ($v) => (float) $v)->all());

        $this->postJson($this->url("/polls/{$poll['id']}/expense"), ['amount' => 90, 'paid_by' => $this->sara->id])
            ->assertStatus(409)->assertJson(['code' => 'already_logged']);
        $this->assertSame(1, Expense::count());

        // الرصيد يشوف المصروف الجديد مثل أي مصروف
        $this->getJson($this->url('/balances'))->assertOk();
    }

    public function test_only_managers_delete_a_poll_and_its_expense_stays(): void
    {
        $poll = $this->makePoll(['أ', 'ب']);
        $this->postJson($this->url("/polls/{$poll['id']}/draw"));
        $this->postJson($this->url("/polls/{$poll['id']}/expense"), ['amount' => 10, 'paid_by' => $this->owner->id])->assertCreated();

        Sanctum::actingAs($this->sara);
        $this->deleteJson($this->url("/polls/{$poll['id']}"))->assertForbidden();

        Sanctum::actingAs($this->owner);
        $this->deleteJson($this->url("/polls/{$poll['id']}"))->assertOk();
        $this->getJson($this->url('/polls'))->assertJsonCount(0, 'data');
        $this->assertSame(1, Expense::count());
    }

    /* ---------------- Checklist ---------------- */

    private function makeItem(array $data = ['name' => 'فحم', 'note' => 'كيسين']): array
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson($this->url('/checklist'), $data)->assertCreated()->json();
    }

    public function test_claim_unclaim_and_conflicts(): void
    {
        $item = $this->makeItem();
        $this->assertSame('open', $item['status']);
        $this->assertSame('كيسين', $item['note']);

        Sanctum::actingAs($this->sara);
        $item = $this->postJson($this->url("/checklist/{$item['id']}/claim"))->assertOk()->json();
        $this->assertSame('claimed', $item['status']);
        $this->assertSame($this->sara->id, $item['claimed_by']['id']);
        $this->postJson($this->url("/checklist/{$item['id']}/claim"))->assertOk(); // مرة ثانية: ما يتغير شي

        Sanctum::actingAs($this->owner);
        $this->postJson($this->url("/checklist/{$item['id']}/claim"))->assertStatus(409)->assertJson(['code' => 'already_claimed']);
        $this->deleteJson($this->url("/checklist/{$item['id']}/claim"))->assertStatus(403)->assertJson(['code' => 'not_yours']);
        $this->postJson($this->url("/checklist/{$item['id']}/expense"), ['amount' => 20])->assertStatus(403);

        Sanctum::actingAs($this->sara);
        $item = $this->deleteJson($this->url("/checklist/{$item['id']}/claim"))->assertOk()->json();
        $this->assertSame('open', $item['status']);
        $this->assertNull($item['claimed_by']);

        Sanctum::actingAs($this->outsider);
        $this->getJson($this->url('/checklist'))->assertForbidden();
        $this->postJson($this->url("/checklist/{$item['id']}/claim"))->assertForbidden();
    }

    public function test_bought_item_becomes_an_expense_paid_by_the_claimer(): void
    {
        $item = $this->makeItem(['name' => 'ثلج']);
        Sanctum::actingAs($this->sara);
        $this->postJson($this->url("/checklist/{$item['id']}/claim"));
        $this->postJson($this->url("/checklist/{$item['id']}/expense"), ['amount' => 0])->assertStatus(422);

        $item = $this->postJson($this->url("/checklist/{$item['id']}/expense"), ['amount' => 25.5])->assertCreated()->json();
        $this->assertSame('bought', $item['status']);
        $this->assertEquals(25.5, $item['expense']['amount']);

        $expense = Expense::with('shares')->findOrFail($item['expense']['id']);
        $this->assertSame('ثلج', $expense->description);
        $this->assertSame($this->sara->id, (int) $expense->paid_by);
        $this->assertCount(2, $expense->shares);

        $this->postJson($this->url("/checklist/{$item['id']}/expense"), ['amount' => 25.5])->assertStatus(409);
        $this->deleteJson($this->url("/checklist/{$item['id']}/claim"))->assertStatus(409);
        $this->assertSame(1, Expense::count());

        // لو انحذف المصروف من القطّة يرجع الغرض «على سارة»
        $this->deleteJson($this->url("/expenses/{$expense->id}"))->assertOk();
        $this->getJson($this->url('/checklist'))->assertJsonPath('data.0.status', 'claimed');
    }

    public function test_item_delete_permissions(): void
    {
        Sanctum::actingAs($this->sara);
        $saras = $this->postJson($this->url('/checklist'), ['name' => 'صحون'])->assertCreated()->json();
        $owners = $this->makeItem();
        $this->assertTrue($owners['can_delete']);

        Sanctum::actingAs($this->sara);
        $this->deleteJson($this->url("/checklist/{$owners['id']}"))->assertForbidden();
        $this->deleteJson($this->url("/checklist/{$saras['id']}"))->assertOk();

        Sanctum::actingAs($this->owner); // صاحب القطّة يحذف أي غرض
        $this->deleteJson($this->url("/checklist/{$owners['id']}"))->assertOk();
        $this->getJson($this->url('/checklist'))->assertJsonCount(0, 'data');
    }

    public function test_checklist_validation(): void
    {
        Sanctum::actingAs($this->owner);
        $this->postJson($this->url('/checklist'), ['name' => ''])->assertStatus(422);
        $this->postJson($this->url('/checklist'), ['name' => str_repeat('a', 121)])->assertStatus(422);
    }
}
