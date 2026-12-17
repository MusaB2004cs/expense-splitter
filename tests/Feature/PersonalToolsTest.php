<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\ExpenseShare;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** «دفتر الذمة» و«مصاريف طلعاتي هالشهر» ونقل بيانات الضيف */
class PersonalToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->me    = User::factory()->create();
        $this->other = User::factory()->create();
    }

    public function test_personal_routes_need_a_login(): void
    {
        $this->getJson('/api/v1/me/ledger')->assertUnauthorized();
        $this->getJson('/api/v1/me/outings?month=2026-12')->assertUnauthorized();
        $this->postJson('/api/v1/me/sync', [])->assertUnauthorized();
    }

    public function test_ledger_add_toggle_delete_and_privacy(): void
    {
        Sanctum::actingAs($this->me);
        $a = $this->postJson('/api/v1/me/ledger', ['direction' => 'owed_to_me', 'person_name' => 'خالد', 'amount' => 50, 'note' => 'عشاء'])
            ->assertCreated()->json();
        $this->assertFalse($a['settled']);
        $this->postJson('/api/v1/me/ledger', ['direction' => 'i_owe', 'person_name' => 'سارة', 'amount' => 20])->assertCreated();
        $this->postJson('/api/v1/me/ledger', ['direction' => 'sideways', 'person_name' => 'x', 'amount' => 1])->assertStatus(422);
        $this->postJson('/api/v1/me/ledger', ['direction' => 'i_owe', 'person_name' => 'x', 'amount' => 0])->assertStatus(422);

        $this->patchJson("/api/v1/me/ledger/{$a['id']}", ['settled' => true])->assertOk()->assertJson(['settled' => true]);
        $list = $this->getJson('/api/v1/me/ledger')->assertOk()->json('data');
        $this->assertCount(2, $list);
        $this->assertSame('سارة', $list[0]['person_name']); // الباقي قبل الخالص

        Sanctum::actingAs($this->other);
        $this->getJson('/api/v1/me/ledger')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson("/api/v1/me/ledger/{$a['id']}", ['settled' => false])->assertNotFound();
        $this->deleteJson("/api/v1/me/ledger/{$a['id']}")->assertNotFound();

        Sanctum::actingAs($this->me);
        $this->patchJson("/api/v1/me/ledger/{$a['id']}", ['settled' => false])->assertJson(['settled' => false]);
        $this->deleteJson("/api/v1/me/ledger/{$a['id']}")->assertOk();
        $this->getJson('/api/v1/me/ledger')->assertJsonCount(1, 'data');
    }

    public function test_outings_summary_counts_personal_entries_and_group_shares_by_month(): void
    {
        Sanctum::actingAs($this->me);
        $this->postJson('/api/v1/me/outings', ['title' => 'قهوة', 'amount' => 30, 'spent_on' => '2026-12-01'])->assertCreated();
        $this->postJson('/api/v1/me/outings', ['title' => 'سينما', 'amount' => 70.5, 'spent_on' => '2026-12-31'])->assertCreated();
        $this->postJson('/api/v1/me/outings', ['title' => 'بر', 'amount' => 100, 'spent_on' => '2026-11-15'])->assertCreated();
        $this->postJson('/api/v1/me/outings', ['title' => 'x', 'amount' => 5, 'spent_on' => '15/12/2026'])->assertStatus(422);

        // حصتي من مصروف قطّة في ديسمبر (بتوقيت UTC) = 40
        $group = Group::create(['name' => 'شلة', 'created_by' => $this->me->id]);
        $group->members()->attach([$this->me->id, $this->other->id]);
        $expense = Expense::create(['group_id' => $group->id, 'paid_by' => $this->other->id, 'description' => 'عشاء', 'amount' => 80]);
        $expense->forceFill(['created_at' => Carbon::parse('2026-12-10 12:00:00', 'UTC')])->save();
        ExpenseShare::create(['expense_id' => $expense->id, 'user_id' => $this->me->id, 'share_amount' => 40]);
        ExpenseShare::create(['expense_id' => $expense->id, 'user_id' => $this->other->id, 'share_amount' => 40]);

        $s = $this->getJson('/api/v1/me/outings?month=2026-12&tz_offset=-180')->assertOk()->json();
        $this->assertSame('2026-12', $s['month']);
        $this->assertNull($s['budget']);
        $this->assertCount(2, $s['entries']);
        $this->assertSame('2026-12-31', $s['entries'][0]['spent_on']); // آخر يوم بالشهر داخل
        $this->assertEquals(['personal' => 100.5, 'groups' => 40, 'total' => 140.5, 'qattat' => 1],
            array_diff_key($s['this_month'], ['by_qatta' => 1]));
        $this->assertEquals([['group_id' => $group->id, 'name' => 'شلة', 'share' => 40, 'expenses' => 1]], $s['this_month']['by_qatta']);
        $this->assertEquals(['personal' => 100, 'groups' => 0, 'total' => 100, 'qattat' => 0, 'by_qatta' => []], $s['last_month']);

        // مصروف الساعة 22:00 UTC يوم 30 نوفمبر = 1 ديسمبر الفجر بتوقيت الرياض
        $late = Expense::create(['group_id' => $group->id, 'paid_by' => $this->me->id, 'description' => 'سحور', 'amount' => 20]);
        $late->forceFill(['created_at' => Carbon::parse('2026-11-30 22:00:00', 'UTC')])->save();
        ExpenseShare::create(['expense_id' => $late->id, 'user_id' => $this->me->id, 'share_amount' => 10]);
        $this->assertEquals(50, $this->getJson('/api/v1/me/outings?month=2026-12&tz_offset=-180')->json('this_month.groups'));
        $this->assertEquals(40, $this->getJson('/api/v1/me/outings?month=2026-12&tz_offset=0')->json('this_month.groups'));

        $this->getJson('/api/v1/me/outings?month=december')->assertStatus(422);

        Sanctum::actingAs($this->other); // ما يشوف مصاريف غيره
        $this->assertCount(0, $this->getJson('/api/v1/me/outings?month=2026-12')->json('entries'));
    }

    public function test_budget_set_clear_and_outing_delete(): void
    {
        Sanctum::actingAs($this->me);
        $this->putJson('/api/v1/me/budget', ['amount' => 800])->assertOk()->assertJson(['budget' => 800]);
        $this->assertEquals(800, $this->getJson('/api/v1/me/outings?month=2026-12')->json('budget'));
        $this->putJson('/api/v1/me/budget', ['amount' => 0])->assertStatus(422);
        $this->putJson('/api/v1/me/budget', ['amount' => null])->assertOk()->assertJson(['budget' => null]);

        $o = $this->postJson('/api/v1/me/outings', ['title' => 'قهوة', 'amount' => 15, 'spent_on' => '2026-12-05'])->json();
        Sanctum::actingAs($this->other);
        $this->deleteJson("/api/v1/me/outings/{$o['id']}")->assertNotFound();
        Sanctum::actingAs($this->me);
        $this->deleteJson("/api/v1/me/outings/{$o['id']}")->assertOk();
    }

    public function test_guest_sync_is_idempotent_and_keeps_an_existing_budget(): void
    {
        Sanctum::actingAs($this->me);
        $payload = [
            'ledger' => [
                ['client_id' => 'g-1', 'direction' => 'owed_to_me', 'person_name' => 'فهد', 'amount' => 25, 'note' => null, 'settled' => false],
                ['client_id' => 'g-2', 'direction' => 'i_owe', 'person_name' => 'نورة', 'amount' => 12.5, 'settled' => true],
            ],
            'outings' => [['client_id' => 'g-3', 'title' => 'فطور', 'amount' => 40, 'spent_on' => '2026-12-02']],
            'budget'  => 600,
        ];

        $this->postJson('/api/v1/me/sync', $payload)->assertOk()->assertJson(['added' => ['ledger' => 2, 'outings' => 1, 'budget' => true]]);
        $this->postJson('/api/v1/me/sync', $payload)->assertOk()->assertJson(['added' => ['ledger' => 0, 'outings' => 0, 'budget' => false]]);

        $ledger = $this->getJson('/api/v1/me/ledger')->json('data');
        $this->assertCount(2, $ledger);
        $this->assertTrue(collect($ledger)->firstWhere('person_name', 'نورة')['settled']);
        $this->assertEquals(600, $this->getJson('/api/v1/me/outings?month=2026-12')->json('budget'));

        // المستخدم الثاني يقدر يستخدم نفس client_id بدون تعارض
        Sanctum::actingAs($this->other);
        $this->postJson('/api/v1/me/sync', ['ledger' => [$payload['ledger'][0]], 'budget' => 900])
            ->assertOk()->assertJson(['added' => ['ledger' => 1, 'budget' => true]]);

        Sanctum::actingAs($this->me);
        $this->postJson('/api/v1/me/sync', ['budget' => 100])->assertJson(['added' => ['budget' => false]]);
        $this->postJson('/api/v1/me/sync', ['ledger' => [['client_id' => 'x', 'direction' => 'bad', 'person_name' => 'a', 'amount' => 1]]])->assertStatus(422);
    }
}
