<?php

namespace App\Services;

use App\Enums\CategoryNature;
use App\Enums\TransactionType;
use App\Models\CashAccount;
use App\Models\CashAccountPocket;
use App\Models\TitheMember;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Perhitungan saldo & rekap keuangan. Semua query memakai SQL portabel
 * (MySQL di aplikasi, SQLite di test) — jangan pakai fungsi tanggal spesifik DB.
 *
 * Aturan hitung:
 * - Pemasukan/pengeluaran "operasional" = kategori ber-nature operational (dasar surplus/defisit).
 * - Titipan & pinjaman dilaporkan terpisah.
 * - Mutasi antar kas: saling meniadakan untuk gereja secara keseluruhan; hanya muncul saat laporan difilter per kas.
 */
class FinanceReportService
{
    private const SIGNED_AMOUNT = "CASE WHEN transactions.type = 'income' THEN transactions.amount ELSE -transactions.amount END";

    /** Saldo sebelum tanggal $before (saldo awal akun + mutasi sebelum tanggal tsb). Null = saldo saat ini. */
    public function balance(?int $cashAccountId = null, ?Carbon $before = null): float
    {
        $opening = (float) CashAccount::query()
            ->when($cashAccountId, fn ($q) => $q->whereKey($cashAccountId), fn ($q) => $q->where('has_pockets', false))
            ->sum('opening_balance');

        $mutation = (float) $this->baseQuery($cashAccountId)
            ->when($before, fn ($q) => $q->whereDate('date', '<', $before))
            ->selectRaw('COALESCE(SUM('.self::SIGNED_AMOUNT.'), 0) as total')
            ->value('total');

        return round($opening + $mutation, 2);
    }

    /** Total mutasi bertanda (pemasukan − pengeluaran) per kas. @return Collection<int, float|string> */
    public function mutationsPerAccount(): Collection
    {
        return Transaction::query()
            ->selectRaw('cash_account_id, COALESCE(SUM('.self::SIGNED_AMOUNT.'), 0) as total')
            ->groupBy('cash_account_id')
            ->pluck('total', 'cash_account_id');
    }

    /** Total mutasi bertanda per pocket. @return Collection<int, float|string> */
    public function mutationsPerPocket(?int $cashAccountId = null): Collection
    {
        return Transaction::query()
            ->whereNotNull('pocket_id')
            ->when($cashAccountId, fn ($q) => $q->where('cash_account_id', $cashAccountId))
            ->selectRaw('pocket_id, COALESCE(SUM('.self::SIGNED_AMOUNT.'), 0) as total')
            ->groupBy('pocket_id')
            ->pluck('total', 'pocket_id');
    }

    /** Saldo pocket saat ini (saldo awal pocket + Σmutasi), opsional tanpa satu transaksi/grup transfer (untuk validasi edit). */
    public function pocketBalance(int $pocketId, ?int $exceptTransactionId = null, ?string $exceptTransferGroup = null): float
    {
        $opening = (float) CashAccountPocket::whereKey($pocketId)->value('opening_balance');

        $mutation = (float) Transaction::query()
            ->where('pocket_id', $pocketId)
            ->when($exceptTransactionId, fn ($q) => $q->whereKeyNot($exceptTransactionId))
            ->when($exceptTransferGroup, fn ($q) => $q->where(fn ($q) => $q->whereNull('transfer_group')->orWhere('transfer_group', '!=', $exceptTransferGroup)))
            ->selectRaw('COALESCE(SUM('.self::SIGNED_AMOUNT.'), 0) as total')
            ->value('total');

        return round($opening + $mutation, 2);
    }

    /**
     * Rincian per pocket untuk satu rekening pada periode: saldo awal, masuk, keluar, saldo akhir.
     *
     * @return Collection<int, array{id:int, name:string, is_active:bool, opening_balance:float, income:float, expense:float, closing_balance:float}>
     */
    public function pocketSummary(int $cashAccountId, Carbon $start, Carbon $end): Collection
    {
        $before = Transaction::query()
            ->where('cash_account_id', $cashAccountId)
            ->whereNotNull('pocket_id')
            ->whereDate('date', '<', $start)
            ->selectRaw('pocket_id, COALESCE(SUM('.self::SIGNED_AMOUNT.'), 0) as total')
            ->groupBy('pocket_id')
            ->pluck('total', 'pocket_id');

        $period = $this->periodQuery($start, $end, $cashAccountId)
            ->whereNotNull('pocket_id')
            ->selectRaw('pocket_id, transactions.type as type, SUM(transactions.amount) as total')
            ->groupBy('pocket_id', 'transactions.type')
            ->get();

        return CashAccountPocket::where('cash_account_id', $cashAccountId)->orderBy('sort_order')->orderBy('id')->get()
            ->map(function (CashAccountPocket $pocket) use ($before, $period) {
                $opening = round((float) $pocket->opening_balance + (float) ($before[$pocket->id] ?? 0), 2);
                $sum = fn (TransactionType $type) => round((float) $period
                    ->filter(fn ($r) => (int) $r->pocket_id === $pocket->id && $this->typeValue($r->type) === $type->value)
                    ->sum('total'), 2);
                $income = $sum(TransactionType::Income);
                $expense = $sum(TransactionType::Expense);

                return [
                    'id' => $pocket->id,
                    'name' => $pocket->name,
                    'is_active' => $pocket->is_active,
                    'opening_balance' => $opening,
                    'income' => $income,
                    'expense' => $expense,
                    'closing_balance' => round($opening + $income - $expense, 2),
                ];
            })
            ->values();
    }

    /**
     * Rekening ber-pocket hanya ikut bila diminta lewat $cashAccountId.
     *
     * @return Collection<int, array{id:int, code:string, name:string, type:string, balance:float}>
     */
    public function balancesPerAccount(?int $cashAccountId = null): Collection
    {
        $mutations = $this->mutationsPerAccount();

        return CashAccount::query()->when($cashAccountId, fn ($q) => $q->whereKey($cashAccountId), fn ($q) => $q->where('has_pockets', false))->orderBy('code')->get()->map(fn (CashAccount $account) => [
            'id' => $account->id,
            'code' => $account->code,
            'name' => $account->name,
            'type' => $account->type->value,
            'balance' => round((float) $account->opening_balance + (float) ($mutations[$account->id] ?? 0), 2),
        ]);
    }

    /**
     * Total periode, dipisah operasional / titipan & pinjaman / mutasi antar kas.
     *
     * @return array{income: float, expense: float, net: float, non_operational_in: float, non_operational_out: float, transfer_in: float, transfer_out: float, change: float}
     */
    public function totals(Carbon $start, Carbon $end, ?int $cashAccountId = null): array
    {
        $rows = $this->periodQuery($start, $end, $cashAccountId)
            ->join('categories', 'categories.id', '=', 'transactions.category_id')
            ->selectRaw('categories.nature as nature, transactions.type as type, SUM(transactions.amount) as total')
            ->groupBy('categories.nature', 'transactions.type')
            ->get();

        $sum = function (array $natures, TransactionType $type) use ($rows): float {
            return round((float) $rows
                ->filter(fn ($r) => in_array($r->nature, $natures, true) && $this->typeValue($r->type) === $type->value)
                ->sum('total'), 2);
        };

        $nonOperational = [CategoryNature::Titipan->value, CategoryNature::Pinjaman->value];
        $transfer = [CategoryNature::Transfer->value];

        $income = $sum([CategoryNature::Operational->value], TransactionType::Income);
        $expense = $sum([CategoryNature::Operational->value], TransactionType::Expense);
        $nonIn = $sum($nonOperational, TransactionType::Income);
        $nonOut = $sum($nonOperational, TransactionType::Expense);
        $transferIn = $sum($transfer, TransactionType::Income);
        $transferOut = $sum($transfer, TransactionType::Expense);

        return [
            'income' => $income,
            'expense' => $expense,
            'net' => round($income - $expense, 2),
            'non_operational_in' => $nonIn,
            'non_operational_out' => $nonOut,
            'transfer_in' => $transferIn,
            'transfer_out' => $transferOut,
            // Perubahan saldo kas total pada periode ini.
            'change' => round($income - $expense + $nonIn - $nonOut + $transferIn - $transferOut, 2),
        ];
    }

    /** Rekap per kategori, dipisah pemasukan & pengeluaran. Mutasi antar kas hanya ikut jika difilter per kas. */
    public function byCategory(Carbon $start, Carbon $end, ?int $cashAccountId = null): array
    {
        $rows = $this->periodQuery($start, $end, $cashAccountId)
            ->join('categories', 'categories.id', '=', 'transactions.category_id')
            ->when(! $cashAccountId, fn ($q) => $q->where('categories.nature', '!=', CategoryNature::Transfer->value))
            ->selectRaw('categories.id, categories.code, categories.name, categories.nature, transactions.type, SUM(transactions.amount) as total, COUNT(*) as count')
            ->addSelect('categories.group as category_group')
            ->groupBy('categories.id', 'categories.code', 'categories.name', 'categories.group', 'categories.nature', 'transactions.type')
            ->orderBy('categories.code')
            ->get()
            ->map(fn ($row) => [
                'category_id' => $row->id,
                'code' => $row->code,
                'name' => $row->name,
                'group' => $row->category_group,
                'nature' => $row->nature,
                'type' => $this->typeValue($row->type),
                'total' => round((float) $row->total, 2),
                'count' => (int) $row->count,
            ]);

        return [
            'income' => $rows->where('type', TransactionType::Income->value)->values(),
            'expense' => $rows->where('type', TransactionType::Expense->value)->values(),
        ];
    }

    /** Pengeluaran operasional per kategori, diurutkan terbesar, dengan persentase & rata-rata per bulan. */
    public function categoryRanking(Carbon $start, Carbon $end): Collection
    {
        $rows = $this->byCategory($start, $end)['expense']
            ->where('nature', CategoryNature::Operational->value)
            ->sortByDesc('total')
            ->values();

        $grandTotal = (float) $rows->sum('total');
        $months = max(1, $this->monthKeys($start, $end)->count());

        return $rows->map(fn (array $row, int $i) => [
            ...$row,
            'rank' => $i + 1,
            'percentage' => $grandTotal > 0 ? round($row['total'] / $grandTotal * 100, 2) : 0,
            'monthly_average' => round($row['total'] / $months, 2),
        ]);
    }

    /** Tren pemasukan/pengeluaran operasional per bulan untuk $months bulan terakhir. */
    public function monthlyTrend(int $months = 12): Collection
    {
        $start = now()->startOfMonth()->subMonths($months - 1);
        $end = now()->endOfMonth();
        $matrix = $this->monthlyMatrix($start, $end);

        return collect($matrix['months'])->map(fn (array $m) => [
            'month' => $m['month'],
            'income' => $m['income'],
            'expense' => $m['expense'],
        ]);
    }

    /**
     * Rekap bulanan: ringkasan per bulan + matriks kelompok/kategori × bulan.
     * Pengganti sheet Rekap Bulanan / Laporan Kas Umum / Analisa bagian 2.
     */
    public function monthlyMatrix(Carbon $start, Carbon $end, ?int $cashAccountId = null): array
    {
        $keys = $this->monthKeys($start, $end);

        // Agregasi per tanggal di DB, digabung per bulan di PHP agar portabel antar DB.
        $daily = $this->periodQuery($start, $end, $cashAccountId)
            ->join('categories', 'categories.id', '=', 'transactions.category_id')
            ->when(! $cashAccountId, fn ($q) => $q->where('categories.nature', '!=', CategoryNature::Transfer->value))
            ->selectRaw('transactions.date as trx_date, transactions.type as trx_type, categories.id as category_id, categories.code, categories.name, categories.nature, SUM(transactions.amount) as total')
            ->addSelect('categories.group as category_group')
            ->groupBy('transactions.date', 'transactions.type', 'categories.id', 'categories.code', 'categories.name', 'categories.group', 'categories.nature')
            ->get()
            ->map(fn ($r) => [
                'month' => Carbon::parse($r->trx_date)->format('Y-m'),
                'type' => $this->typeValue($r->trx_type),
                'category_id' => (int) $r->category_id,
                'code' => $r->code,
                'name' => $r->name,
                'group' => $r->category_group,
                'nature' => $r->nature,
                'total' => (float) $r->total,
            ]);

        $emptyMonths = $keys->mapWithKeys(fn ($k) => [$k => 0.0])->all();

        $section = function (string $type) use ($daily, $emptyMonths) {
            return $daily->where('type', $type)
                ->groupBy(fn ($r) => $r['nature'].'|'.$r['group'])
                ->map(function (Collection $groupRows) use ($emptyMonths) {
                    $first = $groupRows->first();
                    $categories = $groupRows->groupBy('category_id')->map(function (Collection $catRows) use ($emptyMonths) {
                        $months = $emptyMonths;
                        foreach ($catRows as $r) {
                            $months[$r['month']] = round($months[$r['month']] + $r['total'], 2);
                        }

                        return [
                            'category_id' => $catRows->first()['category_id'],
                            'code' => $catRows->first()['code'],
                            'name' => $catRows->first()['name'],
                            'months' => $months,
                            'total' => round(array_sum($months), 2),
                        ];
                    })->sortBy('code')->values();

                    $months = $emptyMonths;
                    foreach ($categories as $c) {
                        foreach ($c['months'] as $k => $v) {
                            $months[$k] = round($months[$k] + $v, 2);
                        }
                    }

                    return [
                        'group' => $first['group'],
                        'nature' => $first['nature'],
                        'months' => $months,
                        'total' => round(array_sum($months), 2),
                        'categories' => $categories,
                    ];
                })
                ->sortBy(fn ($g) => ($g['nature'] === CategoryNature::Operational->value ? '0' : '1').$g['group'])
                ->values();
        };

        $balance = $this->balance($cashAccountId, $start);
        $openingBalance = $balance;

        $summary = $keys->map(function (string $key) use (&$balance, $cashAccountId) {
            $monthStart = Carbon::createFromFormat('Y-m-d', $key.'-01')->startOfDay();
            $totals = $this->totals($monthStart, $monthStart->copy()->endOfMonth(), $cashAccountId);
            $opening = $balance;
            $balance = round($balance + $totals['change'], 2);

            return ['month' => $key, 'opening_balance' => $opening, ...$totals, 'closing_balance' => $balance];
        });

        return [
            'opening_balance' => $openingBalance,
            'closing_balance' => $balance,
            'months' => $summary->values(),
            'income' => $section(TransactionType::Income->value),
            'expense' => $section(TransactionType::Expense->value),
        ];
    }

    /**
     * Ketahanan kas: saldo saat ini dibagi rata-rata pengeluaran operasional per bulan
     * pada $months bulan penuh terakhir.
     *
     * @return array{balance: float, average_expense: float, months: float|null}
     */
    public function cashResilience(int $months = 6): array
    {
        $start = now()->startOfMonth()->subMonths($months);
        $end = now()->startOfMonth()->subDay()->endOfDay();
        $average = round($this->totals($start, $end)['expense'] / $months, 2);
        $balance = $this->balance();

        return [
            'balance' => $balance,
            'average_expense' => $average,
            'months' => $average > 0 ? round($balance / $average, 1) : null,
        ];
    }

    /** Buku kas: saldo awal, daftar transaksi dengan saldo berjalan, saldo akhir. */
    public function ledger(Carbon $start, Carbon $end, ?int $cashAccountId = null, ?int $pocketId = null): array
    {
        $opening = $pocketId
            ? round((float) CashAccountPocket::whereKey($pocketId)->value('opening_balance') + (float) Transaction::query()
                ->where('pocket_id', $pocketId)
                ->whereDate('date', '<', $start)
                ->selectRaw('COALESCE(SUM('.self::SIGNED_AMOUNT.'), 0) as total')
                ->value('total'), 2)
            : $this->balance($cashAccountId, $start);
        $running = $opening;

        $rows = $this->periodQuery($start, $end, $cashAccountId)
            ->when($pocketId, fn ($q) => $q->where('transactions.pocket_id', $pocketId))
            ->with(['category:id,code,name', 'cashAccount:id,code,name', 'pocket:id,name'])
            ->orderBy('date')
            ->orderBy('id')
            ->get()
            ->map(function (Transaction $t) use (&$running) {
                $amount = (float) $t->amount;
                $running += $t->type === TransactionType::Income ? $amount : -$amount;

                return [
                    'id' => $t->id,
                    'number' => $t->number,
                    'date' => $t->date->toDateString(),
                    'description' => $t->description,
                    'counterparty' => $t->counterparty,
                    'category' => $t->category?->name,
                    'cash_account' => $t->cashAccount?->name,
                    'pocket' => $t->pocket?->name,
                    'income' => $t->type === TransactionType::Income ? $amount : 0,
                    'expense' => $t->type === TransactionType::Expense ? $amount : 0,
                    'balance' => round($running, 2),
                ];
            });

        return [
            'opening_balance' => $opening,
            'rows' => $rows,
            'closing_balance' => round($running, 2),
        ];
    }

    /**
     * Laporan keuangan bulanan (siap cetak): kas umum per kelompok & kategori, posisi per kas,
     * dan rekening dana khusus (ber-pocket) per pocket.
     */
    public function monthlyStatement(Carbon $month): array
    {
        $start = $month->copy()->startOfMonth()->startOfDay();
        $end = $month->copy()->endOfMonth()->endOfDay();
        $after = $end->copy()->addDay()->startOfDay();

        $categories = $this->byCategory($start, $end);
        $groups = fn (Collection $rows) => $rows
            ->groupBy('group')
            ->map(fn (Collection $g, string $group) => [
                'group' => $group,
                'total' => round((float) $g->sum('total'), 2),
                'categories' => $g->map(fn ($r) => ['code' => $r['code'], 'name' => $r['name'], 'total' => $r['total']])->values(),
            ])
            ->sortBy(fn (array $g) => $g['categories']->first()['code'] ?? '')
            ->values();
        $operational = fn (Collection $rows) => $rows->where('nature', CategoryNature::Operational->value);
        $nonOperational = fn (Collection $rows) => $rows->whereIn('nature', [CategoryNature::Titipan->value, CategoryNature::Pinjaman->value])
            ->map(fn ($r) => ['code' => $r['code'], 'name' => $r['name'], 'total' => $r['total']])->values();

        $perAccount = Transaction::query()
            ->whereDate('date', '>=', $start)
            ->whereDate('date', '<=', $end)
            ->selectRaw('cash_account_id, transactions.type as type, SUM(transactions.amount) as total')
            ->groupBy('cash_account_id', 'transactions.type')
            ->get();
        $accountRow = function (CashAccount $account) use ($perAccount, $start, $after) {
            $sum = fn (TransactionType $type) => round((float) $perAccount
                ->filter(fn ($r) => (int) $r->cash_account_id === $account->id && $this->typeValue($r->type) === $type->value)
                ->sum('total'), 2);

            return [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'opening_balance' => $this->balance($account->id, $start),
                'income' => $sum(TransactionType::Income),
                'expense' => $sum(TransactionType::Expense),
                'closing_balance' => $this->balance($account->id, $after),
            ];
        };

        $accounts = CashAccount::orderBy('code')->get();
        $active = fn (array $row, CashAccount $a) => $a->is_active || $row['opening_balance'] != 0 || $row['income'] != 0 || $row['expense'] != 0;

        return [
            'month' => $start->format('Y-m'),
            'period' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString()],
            'general' => [
                'opening_balance' => $this->balance(null, $start),
                'totals' => $this->totals($start, $end),
                'closing_balance' => $this->balance(null, $after),
                'income' => $groups($operational($categories['income'])),
                'expense' => $groups($operational($categories['expense'])),
                'non_operational_in' => $nonOperational($categories['income']),
                'non_operational_out' => $nonOperational($categories['expense']),
                'accounts' => $accounts->where('has_pockets', false)
                    ->map(fn (CashAccount $a) => [$accountRow($a), $a])
                    ->filter(fn ($pair) => $active(...$pair))
                    ->map(fn ($pair) => $pair[0])->values(),
            ],
            'pocket_accounts' => $accounts->where('has_pockets', true)
                ->map(fn (CashAccount $a) => [...$accountRow($a), 'pockets' => $this->pocketSummary($a->id, $start, $end)])
                ->values(),
        ];
    }

    /**
     * Laporan bulanan rinci per transaksi (kas umum), dua kolom pemasukan | pengeluaran dikelompokkan per kelompok kategori.
     * Kas Natal (kas bernama "Natal", rekening sendiri) dipisah ke kotak tersendiri dan tidak ikut kolom/saldo utama.
     * Mutasi antar kas umum saling meniadakan sehingga dibuang; mutasi ke/dari rekening lain (dana khusus, Kas Natal) tetap tampil
     * agar saldo awal + total pemasukan − total pengeluaran = saldo akhir.
     * $cashAccountId diisi = laporan satu rekening saja (mis. Kas Natal); tanpa kotak Kas Natal.
     */
    public function monthlyDetail(Carbon $month, bool $initials = true, bool $groupAllowance = true, bool $hideClaimant = true, ?int $cashAccountId = null): array
    {
        $start = $month->copy()->startOfMonth()->startOfDay();
        $end = $month->copy()->endOfMonth()->endOfDay();
        $after = $end->copy()->addDay()->startOfDay();

        if ($cashAccountId) {
            $generalAccounts = CashAccount::whereKey($cashAccountId)->get();
            $natalAccounts = new EloquentCollection;
        } else {
            [$natalAccounts, $generalAccounts] = CashAccount::where('has_pockets', false)->orderBy('code')->get()
                ->partition(fn (CashAccount $a) => str_contains(mb_strtolower($a->name), 'natal'));
        }
        $sumBalance = fn (Carbon $before) => round((float) $generalAccounts->sum(fn (CashAccount $a) => $this->balance($a->id, $before)), 2);

        $rows = $this->periodQuery($start, $end, $cashAccountId)
            ->whereNotIn('transactions.cash_account_id', $natalAccounts->modelKeys())
            ->join('categories', 'categories.id', '=', 'transactions.category_id')
            ->select('transactions.id', 'transactions.date', 'transactions.type', 'transactions.amount', 'transactions.description', 'transactions.counterparty', 'transactions.transfer_group')
            ->addSelect('categories.code as category_code', 'categories.name as category_name', 'categories.group as category_group', 'categories.nature as category_nature')
            ->orderBy('categories.code')
            ->orderBy('transactions.date')
            ->orderBy('transactions.id')
            ->get();

        // Grup transfer yang kedua kakinya ada di kas umum = perpindahan internal, tidak mengubah saldo gabungan.
        $internalTransfers = $rows->where('category_nature', CategoryNature::Transfer->value)
            ->whereNotNull('transfer_group')
            ->groupBy('transfer_group')
            ->filter(fn (Collection $legs) => $legs->pluck('type')->map(fn ($t) => $this->typeValue($t))->unique()->count() === 2)
            ->keys();
        $rows = $rows->reject(fn ($r) => $r->transfer_group !== null && $internalTransfers->contains($r->transfer_group));

        // Nama pemberi yang terdaftar di master perpuluhan → label nomor/alias.
        $donors = $initials
            ? TitheMember::get(['code', 'name', 'alias'])->mapWithKeys(fn (TitheMember $m) => [mb_strtolower(trim($m->name)) => $m->label])
            : collect();
        $allowanceGroup = $rows->first(fn ($r) => str_contains(mb_strtolower((string) $r->category_group), 'tunjangan'))?->category_group ?? 'Tunjangan';

        $line = fn ($r) => [
            'id' => $r->id,
            'date' => Carbon::parse($r->date)->toDateString(),
            'description' => match (true) {
                $initials && $this->typeValue($r->type) === TransactionType::Income->value => $this->donorLabel($r->description, $r->counterparty, $r->category_name, $donors),
                $hideClaimant && $this->typeValue($r->type) === TransactionType::Expense->value => $this->stripClaimant($r->description, $r->category_name),
                default => trim((string) $r->description) !== '' ? $r->description : $r->category_name,
            },
            'category' => $r->category_name,
            'amount' => round((float) $r->amount, 2),
        ];
        // Kelompok tunjangan (termasuk viatikum) diringkas menjadi satu baris per kategori (Hamba Tuhan / Pekerja Gereja / Viatikum).
        $lines = fn (Collection $g, string $group, TransactionType $type) => $groupAllowance && $type === TransactionType::Expense && str_contains(mb_strtolower($group), 'tunjangan')
            ? $g->groupBy('category_code')->sortKeys()->map(fn (Collection $c) => [
                'id' => $c->first()->id,
                'date' => null,
                'description' => $c->first()->category_name,
                'category' => $c->first()->category_name,
                'amount' => round((float) $c->sum('amount'), 2),
            ])->values()
            : $g->map($line)
                // Pengeluaran diurutkan per tanggal dalam kelompoknya (pemasukan tetap per kategori lalu tanggal).
                ->when($type === TransactionType::Expense, fn (Collection $c) => $c->sortBy([['date', 'asc'], ['id', 'asc']]))
                ->values();

        $section = function (TransactionType $type) use ($rows, $lines, $groupAllowance, $allowanceGroup): Collection {
            $label = fn ($r) => match ($r->category_nature) {
                CategoryNature::Operational->value => $groupAllowance && $type === TransactionType::Expense && str_contains(mb_strtolower($r->category_name), 'viatikum')
                    ? $allowanceGroup
                    : ($r->category_group ?: $r->category_name),
                CategoryNature::Transfer->value => 'Mutasi Antar Rekening',
                default => 'Titipan & Pinjaman',
            };
            $order = fn ($r) => match ($r->category_nature) {
                CategoryNature::Operational->value => 0,
                CategoryNature::Transfer->value => 2,
                default => 1,
            };

            return $rows->filter(fn ($r) => $this->typeValue($r->type) === $type->value)
                ->groupBy($label)
                ->map(fn (Collection $g, string $group) => [
                    'group' => $group,
                    'order' => $order($g->first()),
                    'code' => $g->first()->category_code,
                    'total' => round((float) $g->sum('amount'), 2),
                    'rows' => $lines($g, $group, $type),
                ])
                ->sortBy([['order', 'asc'], ['code', 'asc']])
                ->map(fn (array $g) => collect($g)->except(['order', 'code'])->all())
                ->values();
        };

        $income = $section(TransactionType::Income);
        $expense = $section(TransactionType::Expense);
        $operational = fn (TransactionType $type) => round((float) $rows
            ->filter(fn ($r) => $r->category_nature === CategoryNature::Operational->value && $this->typeValue($r->type) === $type->value)
            ->sum('amount'), 2);
        $operationalIn = $operational(TransactionType::Income);
        $operationalOut = $operational(TransactionType::Expense);

        $natalMutations = $this->periodQuery($start, $end)
            ->whereIn('transactions.cash_account_id', $natalAccounts->modelKeys())
            ->selectRaw('cash_account_id, transactions.type as type, SUM(transactions.amount) as total')
            ->groupBy('cash_account_id', 'transactions.type')
            ->get();

        return [
            'month' => $start->format('Y-m'),
            'period' => ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString()],
            'cash_account' => $cashAccountId ? $generalAccounts->map(fn (CashAccount $a) => ['id' => $a->id, 'name' => $a->name])->first() : null,
            'opening_balance' => $sumBalance($start),
            'closing_balance' => $sumBalance($after),
            'total_income' => round((float) $income->sum('total'), 2),
            'total_expense' => round((float) $expense->sum('total'), 2),
            'operational' => ['income' => $operationalIn, 'expense' => $operationalOut, 'net' => round($operationalIn - $operationalOut, 2)],
            'income' => $income,
            'expense' => $expense,
            // Kas Natal (rekening sendiri): ringkasan mutasi per kas, terpisah dari kas umum.
            'natal_accounts' => $natalAccounts
                ->map(function (CashAccount $a) use ($natalMutations, $start, $after) {
                    $sum = fn (TransactionType $type) => round((float) $natalMutations
                        ->filter(fn ($r) => (int) $r->cash_account_id === $a->id && $this->typeValue($r->type) === $type->value)
                        ->sum('total'), 2);

                    return [
                        'id' => $a->id,
                        'name' => $a->name,
                        'is_active' => $a->is_active,
                        'opening_balance' => $this->balance($a->id, $start),
                        'income' => $sum(TransactionType::Income),
                        'expense' => $sum(TransactionType::Expense),
                        'closing_balance' => $this->balance($a->id, $after),
                    ];
                })
                ->filter(fn (array $a) => $a['is_active'] || $a['opening_balance'] != 0 || $a['income'] != 0 || $a['expense'] != 0)
                ->map(fn (array $a) => collect($a)->except('is_active')->all())
                ->values(),
        ];
    }

    /**
     * Posisi dana per tanggal: total uang di semua kas, dipilah menjadi dana khusus (rekening ber-pocket),
     * titipan yang belum disalurkan, utang pinjaman, dan sisanya = dana bebas (operasional).
     * Pinjaman bersih negatif = uang gereja dipinjamkan (piutang, ditampilkan sebagai informasi).
     */
    public function fundPosition(Carbon $date): array
    {
        $after = $date->copy()->addDay()->startOfDay();
        $accounts = CashAccount::orderBy('code')->get();
        $balances = $accounts->map(fn (CashAccount $a) => [
            'id' => $a->id,
            'name' => $a->name,
            'type' => $a->type->value,
            'has_pockets' => (bool) $a->has_pockets,
            'is_active' => (bool) $a->is_active,
            'balance' => $this->balance($a->id, $after),
        ])->filter(fn ($a) => $a['is_active'] || $a['balance'] != 0)->values();

        // Titipan & pinjaman bersih (masuk − keluar) per kategori, hanya kas umum (rekening ber-pocket sudah dipisah utuh).
        $nonOperational = $this->baseQuery()
            ->whereDate('transactions.date', '<', $after)
            ->join('categories', 'categories.id', '=', 'transactions.category_id')
            ->whereIn('categories.nature', [CategoryNature::Titipan->value, CategoryNature::Pinjaman->value])
            ->selectRaw('categories.id, categories.code, categories.name, categories.nature, COALESCE(SUM('.self::SIGNED_AMOUNT.'), 0) as total')
            ->groupBy('categories.id', 'categories.code', 'categories.name', 'categories.nature')
            ->orderBy('categories.code')
            ->get()
            ->map(fn ($r) => ['code' => $r->code, 'name' => $r->name, 'nature' => $r->nature, 'net' => round((float) $r->total, 2)])
            ->filter(fn ($r) => $r['net'] != 0)
            ->values();

        $total = round((float) $balances->sum('balance'), 2);
        $special = round((float) $balances->where('has_pockets', true)->sum('balance'), 2);
        $deposits = round((float) $nonOperational->where('nature', CategoryNature::Titipan->value)->sum('net'), 2);
        $loanNet = round((float) $nonOperational->where('nature', CategoryNature::Pinjaman->value)->sum('net'), 2);
        $debt = max(0.0, $loanNet);

        return [
            'date' => $date->toDateString(),
            'total' => $total,
            'special_funds' => $special,
            'deposits' => $deposits,
            'loan_debt' => $debt,
            'loan_receivable' => max(0.0, -$loanNet),
            'free_funds' => round($total - $special - $deposits - $debt, 2),
            'accounts' => $balances,
            'pockets' => $accounts->where('has_pockets', true)->values()->map(fn (CashAccount $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'pockets' => $this->pocketSummary($a->id, $date->copy()->startOfDay(), $date->copy()->endOfDay())
                    ->map(fn ($p) => ['id' => $p['id'], 'name' => $p['name'], 'balance' => $p['closing_balance']])->values(),
            ]),
            'non_operational' => $nonOperational,
        ];
    }

    /**
     * Titipan & pinjaman per kategori dan per nama (counterparty): saldo awal, masuk, keluar, sisa, rincian periode.
     * Semua kas ikut (termasuk rekening ber-pocket), nama kas ditampilkan per transaksi.
     */
    public function depositsLoans(Carbon $start, Carbon $end): Collection
    {
        $rows = Transaction::query()
            ->join('categories', 'categories.id', '=', 'transactions.category_id')
            ->whereIn('categories.nature', [CategoryNature::Titipan->value, CategoryNature::Pinjaman->value])
            ->whereDate('transactions.date', '<=', $end)
            ->with(['cashAccount:id,name', 'pocket:id,name'])
            ->select('transactions.*', 'categories.code as category_code', 'categories.name as category_name', 'categories.nature as category_nature')
            ->orderBy('transactions.date')
            ->orderBy('transactions.id')
            ->get();

        $startDate = $start->toDateString();

        return $rows->groupBy('category_id')->map(function (Collection $catRows) use ($startDate) {
            $first = $catRows->first();
            $people = $catRows->groupBy(fn (Transaction $t) => trim((string) $t->counterparty))->map(function (Collection $items, string $name) use ($startDate) {
                $signed = fn (Transaction $t) => $t->type === TransactionType::Income ? (float) $t->amount : -(float) $t->amount;
                $before = $items->filter(fn (Transaction $t) => $t->date->toDateString() < $startDate);
                $period = $items->filter(fn (Transaction $t) => $t->date->toDateString() >= $startDate);
                $opening = round($before->sum($signed), 2);
                $in = round((float) $period->where('type', TransactionType::Income)->sum('amount'), 2);
                $out = round((float) $period->where('type', TransactionType::Expense)->sum('amount'), 2);

                return [
                    'name' => $name !== '' ? $name : '(tanpa nama)',
                    'opening' => $opening,
                    'income' => $in,
                    'expense' => $out,
                    'closing' => round($opening + $in - $out, 2),
                    'transactions' => $period->map(fn (Transaction $t) => [
                        'id' => $t->id,
                        'date' => $t->date->toDateString(),
                        'number' => $t->number,
                        'description' => $t->description,
                        'cash_account' => $t->pocket ? "{$t->cashAccount?->name} · {$t->pocket->name}" : $t->cashAccount?->name,
                        'income' => $t->type === TransactionType::Income ? (float) $t->amount : 0,
                        'expense' => $t->type === TransactionType::Expense ? (float) $t->amount : 0,
                    ])->values(),
                ];
            })->filter(fn ($p) => $p['opening'] != 0 || $p['transactions']->isNotEmpty())->sortBy('name')->values();

            return [
                'category_id' => (int) $first->category_id,
                'code' => $first->category_code,
                'name' => $first->category_name,
                'nature' => $first->category_nature,
                'opening' => round((float) $people->sum('opening'), 2),
                'income' => round((float) $people->sum('income'), 2),
                'expense' => round((float) $people->sum('expense'), 2),
                'closing' => round((float) $people->sum('closing'), 2),
                'people' => $people,
            ];
        })->filter(fn ($c) => $c['people']->isNotEmpty())->sortBy('code')->values();
    }

    /**
     * Perbandingan tahun ini vs tahun lalu (kas umum, operasional): per bulan dan per kelompok kategori.
     */
    public function yearComparison(int $year): array
    {
        $build = fn (int $y) => $this->monthlyMatrix(Carbon::create($y, 1, 1)->startOfDay(), Carbon::create($y, 12, 31)->endOfDay());
        $current = $build($year);
        $previous = $build($year - 1);

        $months = collect(range(0, 11))->map(fn (int $i) => [
            'month' => $i + 1,
            'income' => $current['months'][$i]['income'],
            'expense' => $current['months'][$i]['expense'],
            'prev_income' => $previous['months'][$i]['income'],
            'prev_expense' => $previous['months'][$i]['expense'],
        ]);

        $groups = function (string $type) use ($current, $previous) {
            $operational = fn (Collection $g) => $g->where('nature', CategoryNature::Operational->value)->pluck('total', 'group');
            $now = $operational($current[$type]);
            $before = $operational($previous[$type]);

            return $now->keys()->merge($before->keys())->unique()->map(fn (string $group) => [
                'group' => $group,
                'total' => round((float) ($now[$group] ?? 0), 2),
                'prev_total' => round((float) ($before[$group] ?? 0), 2),
            ])->sortByDesc(fn ($g) => max($g['total'], $g['prev_total']))->values();
        };

        $sum = fn (string $key) => round((float) $months->sum($key), 2);

        return [
            'year' => $year,
            'previous_year' => $year - 1,
            'months' => $months,
            'totals' => [
                'income' => $sum('income'),
                'expense' => $sum('expense'),
                'prev_income' => $sum('prev_income'),
                'prev_expense' => $sum('prev_expense'),
            ],
            'groups' => ['income' => $groups('income'), 'expense' => $groups('expense')],
        ];
    }

    /** @return Collection<int, string> daftar 'Y-m' dari $start s/d $end */
    public function monthKeys(Carbon $start, Carbon $end): Collection
    {
        $keys = collect();
        for ($m = $start->copy()->startOfMonth(); $m->lte($end); $m->addMonth()) {
            $keys->push($m->format('Y-m'));
        }

        return $keys;
    }

    /**
     * Nama pemberi yang terdaftar di master perpuluhan diganti label nomor/alias ("Perpuluhan Lidya Liem" → "Perpuluhan 002/LL").
     * Nama di luar master atau kode yang sudah diinput dibiarkan apa adanya.
     *
     * @param  Collection<string, string>  $donors  nama (huruf kecil) → label
     */
    private function donorLabel(?string $description, ?string $counterparty, string $categoryName, Collection $donors): string
    {
        $description = trim((string) $description);
        $name = trim((string) $counterparty);
        $label = $donors[mb_strtolower($name)] ?? null;

        if ($name === '' || $label === null) {
            return $description !== '' ? $description : $categoryName;
        }

        return $description !== '' && str_contains($description, $name)
            ? str_replace($name, $label, $description)
            : $categoryName.' '.$label;
    }

    /**
     * Keterangan pengeluaran tanpa nama pengklaim: awalan "LPJ <nomor>: " dan teks mulai dari gelar/sapaan dibuang
     * ("LPJ PD-202611-0001: Claim Nota Xenia Ev. Daniel" → "Claim Nota Xenia").
     */
    private function stripClaimant(?string $description, string $categoryName): string
    {
        $text = preg_replace('/^LPJ\s+\S+:\s*/u', '', trim((string) $description));
        $text = preg_replace('/\s*\b(?:Ev|Lz|Pdt|Pnt|Dkn|Bpk|Bp|Sdri|Sdr)\b\.?(?:\s.*)?$/iu', '', $text);
        $text = trim((string) $text, " \t-–,:");

        return $text !== '' ? $text : $categoryName;
    }

    private function typeValue(mixed $type): string
    {
        return $type instanceof TransactionType ? $type->value : (string) $type;
    }

    /** Tanpa filter kas = "Semua kas": rekening ber-pocket (dana khusus) dikecualikan. */
    private function baseQuery(?int $cashAccountId = null): Builder
    {
        return Transaction::query()->when(
            $cashAccountId,
            fn ($q) => $q->where('transactions.cash_account_id', $cashAccountId),
            fn ($q) => $q->whereNotIn('transactions.cash_account_id', CashAccount::select('id')->where('has_pockets', true)),
        );
    }

    private function periodQuery(Carbon $start, Carbon $end, ?int $cashAccountId = null): Builder
    {
        return $this->baseQuery($cashAccountId)
            ->whereDate('transactions.date', '>=', $start)
            ->whereDate('transactions.date', '<=', $end);
    }
}
