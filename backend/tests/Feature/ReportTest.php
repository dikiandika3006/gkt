<?php

namespace Tests\Feature;

use App\Enums\CategoryNature;
use App\Enums\TransactionType;
use App\Models\CashAccount;
use App\Models\Category;
use App\Models\TitheMember;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    private CashAccount $cash;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create());

        $this->cash = CashAccount::factory()->create(['opening_balance' => 1_000_000]);
        $income = Category::factory()->create();
        $expense = Category::factory()->expense()->create();

        $make = fn (string $date, TransactionType $type, int $amount) => Transaction::factory()->create([
            'date' => $date,
            'type' => $type,
            'category_id' => $type === TransactionType::Income ? $income->id : $expense->id,
            'cash_account_id' => $this->cash->id,
            'amount' => $amount,
        ]);

        $make('2026-09-15', TransactionType::Income, 500_000);   // sebelum periode
        $make('2026-10-01', TransactionType::Income, 300_000);
        $make('2026-10-10', TransactionType::Expense, 200_000);
        $make('2026-10-31', TransactionType::Income, 100_000);
        $make('2026-11-01', TransactionType::Expense, 50_000);   // sesudah periode
    }

    public function test_summary_calculates_opening_and_closing_balance(): void
    {
        $this->getJson('/api/reports/summary?start_date=2026-10-01&end_date=2026-10-31')
            ->assertOk()
            ->assertJson([
                'opening_balance' => 1_500_000,
                'income' => 400_000,
                'expense' => 200_000,
                'net' => 200_000,
                'closing_balance' => 1_700_000,
            ])
            ->assertJsonCount(1, 'categories.income')
            ->assertJsonCount(1, 'categories.expense');
    }

    public function test_cash_account_list_shows_current_balance(): void
    {
        Transaction::factory()->create(['cash_account_id' => $this->cash->id, 'amount' => 999_000])->delete();

        $this->getJson('/api/cash-accounts')
            ->assertOk()
            ->assertJsonPath('data.0.opening_balance', 1_000_000)
            ->assertJsonPath('data.0.current_balance', 1_650_000);
    }

    public function test_cash_flow_has_running_balance(): void
    {
        $response = $this->getJson('/api/reports/cash-flow?start_date=2026-10-01&end_date=2026-10-31&cash_account_id='.$this->cash->id)
            ->assertOk()
            ->assertJsonCount(3, 'rows');

        $this->assertEquals([1_800_000, 1_600_000, 1_700_000], array_column($response->json('rows'), 'balance'));
        $this->assertEquals(1_700_000, $response->json('closing_balance'));
    }

    public function test_dashboard_returns_summary(): void
    {
        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonStructure(['month' => ['income', 'expense', 'net'], 'total_balance', 'balances', 'trend', 'recent_transactions'])
            ->assertJsonCount(12, 'trend')
            ->assertJsonPath('total_balance', 1_650_000);
    }

    public function test_monthly_statement_shows_general_cash_and_pocket_accounts(): void
    {
        $special = CashAccount::factory()->create(['has_pockets' => true, 'opening_balance' => 300_000]);
        $pocket = $special->pockets()->create(['name' => 'Natal', 'opening_balance' => 300_000]);
        Transaction::factory()->create(['date' => '2026-10-05', 'cash_account_id' => $special->id, 'pocket_id' => $pocket->id, 'amount' => 50_000]);

        $this->getJson('/api/reports/monthly-statement?month=2026-10')
            ->assertOk()
            ->assertJsonPath('month', '2026-10')
            ->assertJsonPath('general.opening_balance', 1_500_000)
            ->assertJsonPath('general.totals.income', 400_000)
            ->assertJsonPath('general.totals.expense', 200_000)
            ->assertJsonPath('general.closing_balance', 1_700_000)
            ->assertJsonPath('general.accounts.0.closing_balance', 1_700_000)
            ->assertJsonPath('pocket_accounts.0.pockets.0.name', 'Natal')
            ->assertJsonPath('pocket_accounts.0.pockets.0.closing_balance', 350_000)
            ->assertJsonPath('header.signers.0.title', 'Bendahara');

        $this->get('/api/reports/monthly-statement/export?month=2026-10')->assertOk();
    }

    public function test_monthly_detail_lists_transactions_per_group_and_balances(): void
    {
        $petty = CashAccount::factory()->create(['name' => 'Kas Natal Umum 2026', 'opening_balance' => 0]);
        $special = CashAccount::factory()->create(['has_pockets' => true, 'opening_balance' => 0]);
        $pocket = $special->pockets()->create(['name' => 'Dana Kematian', 'opening_balance' => 0]);
        $titipan = Category::factory()->nature(CategoryNature::Titipan)->create(['name' => 'Titipan Bantuan', 'group' => 'Titipan']);
        Transaction::factory()->create(['date' => '2026-10-20', 'type' => TransactionType::Income, 'category_id' => $titipan->id, 'cash_account_id' => $this->cash->id, 'amount' => 40_000, 'description' => '']);

        $base = ['date' => '2026-10-15', 'from_cash_account_id' => $this->cash->id, 'description' => 'Pindah dana'];
        $transfers = app(TransferService::class);
        $transfers->create([...$base, 'to_cash_account_id' => $petty->id, 'amount' => 70_000], null);
        // Antar kas umum: saling meniadakan, tidak tampil.
        $transfers->create([...$base, 'to_cash_account_id' => CashAccount::factory()->create(['name' => 'Kas Kecil', 'opening_balance' => 0])->id, 'amount' => 10_000], null);
        $transfers->create([...$base, 'to_cash_account_id' => $special->id, 'to_pocket_id' => $pocket->id, 'amount' => 25_000], null);

        $data = $this->getJson('/api/reports/monthly-detail?month=2026-10')
            ->assertOk()
            ->assertJsonPath('month', '2026-10')
            ->assertJsonPath('opening_balance', 1_500_000)
            ->assertJsonPath('income.0.group', 'Persembahan Syukur')
            ->assertJsonPath('income.0.total', 400_000)
            ->assertJsonCount(2, 'income.0.rows')
            ->assertJsonPath('income.1.group', 'Titipan & Pinjaman')
            ->assertJsonPath('income.1.rows.0.description', 'Titipan Bantuan')
            ->assertJsonPath('expense.0.group', 'Pengeluaran')
            ->assertJsonPath('expense.1.group', 'Mutasi Antar Rekening')
            ->assertJsonPath('expense.1.total', 95_000)
            ->assertJsonCount(2, 'expense')
            ->assertJsonCount(1, 'natal_accounts')
            ->assertJsonPath('natal_accounts.0.name', 'Kas Natal Umum 2026')
            ->assertJsonPath('natal_accounts.0.opening_balance', 0)
            ->assertJsonPath('natal_accounts.0.income', 70_000)
            ->assertJsonPath('natal_accounts.0.expense', 0)
            ->assertJsonPath('natal_accounts.0.closing_balance', 70_000)
            ->assertJsonPath('header.signers.0.title', 'Bendahara')
            ->json();

        $this->assertEquals(440_000, $data['total_income']);
        $this->assertEquals(295_000, $data['total_expense']);
        $this->assertEquals(1_645_000, $data['closing_balance']);
        $this->assertNull($data['cash_account']);

        // Satu rekening saja: Kas Natal dengan mutasi masuk dari kas umum, tanpa kotak Kas Natal.
        $natal = $this->getJson("/api/reports/monthly-detail?month=2026-10&cash_account_id={$petty->id}")
            ->assertOk()
            ->assertJsonPath('cash_account.name', 'Kas Natal Umum 2026')
            ->assertJsonPath('opening_balance', 0)
            ->assertJsonPath('closing_balance', 70_000)
            ->assertJsonPath('income.0.group', 'Mutasi Antar Rekening')
            ->assertJsonPath('income.0.total', 70_000)
            ->assertJsonCount(0, 'expense')
            ->assertJsonCount(0, 'natal_accounts')
            ->json();
        $this->assertEquals($natal['opening_balance'] + $natal['total_income'] - $natal['total_expense'], $natal['closing_balance']);
        $this->getJson('/api/reports/monthly-detail?month=2026-10&cash_account_id=999999')->assertUnprocessable();
        $this->get("/api/reports/monthly-detail/export?month=2026-10&cash_account_id={$petty->id}")->assertOk();
        $this->assertEquals($data['opening_balance'] + $data['total_income'] - $data['total_expense'], $data['closing_balance']);

        $this->get('/api/reports/monthly-detail/export?month=2026-10')->assertOk();
    }

    public function test_monthly_detail_display_options(): void
    {
        TitheMember::factory()->create(['code' => 7, 'name' => 'Budi Santoso Wijaya', 'alias' => 'BSW']);
        $tithe = Category::factory()->create(['code' => '4-100', 'name' => 'Perpuluhan', 'group' => 'Perpuluhan']);
        $pastor = Category::factory()->expense()->create(['code' => '5-100', 'name' => 'Tunjangan Hamba Tuhan', 'group' => 'Tunjangan']);
        $worker = Category::factory()->expense()->create(['code' => '5-110', 'name' => 'Tunjangan Pekerja Gereja', 'group' => 'Tunjangan']);
        $viaticum = Category::factory()->expense()->create(['code' => '5-230', 'name' => 'Viatikum', 'group' => 'Pengeluaran']);
        $fuel = Category::factory()->expense()->create(['code' => '5-240', 'name' => 'Biaya BBM', 'group' => 'Pengeluaran']);
        $make = fn (Category $c, TransactionType $type, ?string $who, int $amount, ?string $description = null) => Transaction::factory()->create([
            'date' => '2026-10-05', 'type' => $type, 'category_id' => $c->id, 'cash_account_id' => $this->cash->id,
            'amount' => $amount, 'counterparty' => $who, 'description' => $description ?? "{$c->name} {$who}",
        ]);
        $make($tithe, TransactionType::Income, 'Budi Santoso Wijaya', 100_000);
        $make($tithe, TransactionType::Income, 'Anis Wahyuningsih', 75_000);
        $make($tithe, TransactionType::Income, '127/YKSW', 50_000);
        $make($pastor, TransactionType::Expense, 'Lz Andreas', 300_000);
        $make($pastor, TransactionType::Expense, 'Dapen Lz Andreas', 60_000);
        $make($worker, TransactionType::Expense, 'Yohanes Koster', 90_000);
        $make($viaticum, TransactionType::Expense, 'Pdt. Sia', 40_000);
        $make($fuel, TransactionType::Expense, null, 35_000, 'LPJ PD-202610-0001: Claim Nota Xenia Ev. Daniel');

        $default = $this->getJson('/api/reports/monthly-detail?month=2026-10')->assertOk()->json();
        $titheRows = collect($default['income'])->firstWhere('group', 'Perpuluhan')['rows'];
        $this->assertEqualsCanonicalizing(['Perpuluhan 007/BSW', 'Perpuluhan Anis Wahyuningsih', 'Perpuluhan 127/YKSW'], array_column($titheRows, 'description'));
        $allowance = collect($default['expense'])->firstWhere('group', 'Tunjangan');
        $this->assertSame(
            [['Tunjangan Hamba Tuhan', 360_000], ['Tunjangan Pekerja Gereja', 90_000], ['Viatikum', 40_000]],
            array_map(fn ($r) => [$r['description'], (int) $r['amount']], $allowance['rows']),
        );
        $this->assertNull($allowance['rows'][0]['date']);
        $this->assertEquals(490_000, $allowance['total']);
        $expenseRows = collect($default['expense'])->firstWhere('group', 'Pengeluaran')['rows'];
        $this->assertContains('Claim Nota Xenia', array_column($expenseRows, 'description'));
        $this->assertNotContains('Viatikum', array_column($expenseRows, 'category'));
        $dates = array_column($expenseRows, 'date');
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates);

        $raw = $this->getJson('/api/reports/monthly-detail?month=2026-10&initials=0&group_allowance=0&hide_claimant=0')->assertOk()->json();
        $this->assertContains('Perpuluhan Budi Santoso Wijaya', array_column(collect($raw['income'])->firstWhere('group', 'Perpuluhan')['rows'], 'description'));
        $this->assertCount(3, collect($raw['expense'])->firstWhere('group', 'Tunjangan')['rows']);
        $rawExpense = array_column(collect($raw['expense'])->firstWhere('group', 'Pengeluaran')['rows'], 'description');
        $this->assertContains('LPJ PD-202610-0001: Claim Nota Xenia Ev. Daniel', $rawExpense);
        $this->assertContains('Viatikum Pdt. Sia', $rawExpense);
        $this->assertEquals($default['closing_balance'], $raw['closing_balance']);
        $this->assertEquals($default['total_expense'], $raw['total_expense']);

        $this->get('/api/reports/monthly-detail/export?month=2026-10')->assertOk();
    }
}
