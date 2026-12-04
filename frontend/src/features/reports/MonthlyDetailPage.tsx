import { Fragment, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { format, subMonths } from 'date-fns'
import { Card, CardContent } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { api } from '@/lib/api'
import { formatDate, formatRupiah } from '@/lib/format'
import { cn } from '@/lib/utils'
import type { MonthlyDetail, MonthlyDetailGroup } from '@/types'
import { CashAccountFilter, DateInput, Field, ReportToolbar } from './components'

const money = (v: number) => (v < 0 ? `(${formatRupiah(-v)})` : formatRupiah(v))
const num = 'px-1.5 py-0.5 text-right tabular-nums whitespace-nowrap'
const cell = 'border-x border-foreground/30 px-1.5 py-0.5'

/** Satu sisi (Pemasukan / Pengeluaran): judul kelompok, baris transaksi, total kelompok di baris terakhirnya. */
function Side({ title, groups, total, totalLabel }: { title: string; groups: MonthlyDetailGroup[]; total: number; totalLabel: string }) {
  return (
    <table className="w-full border border-foreground/60 text-sm print:text-[11px]">
      <thead>
        <tr className="border-b border-foreground/60 bg-muted/60 print:bg-transparent">
          <th colSpan={4} className="py-1 font-bold uppercase tracking-wide">
            {title}
          </th>
        </tr>
        <tr className="border-b border-foreground/60 text-xs">
          <th className={cn(cell, 'w-8 text-center')}>Tgl</th>
          <th className={cn(cell, 'text-left')}>Keterangan</th>
          <th className={cn(cell, 'w-28 text-right')}>Jumlah</th>
          <th className={cn(cell, 'w-28 text-right')}>Total</th>
        </tr>
      </thead>
      <tbody>
        {groups.length === 0 && (
          <tr>
            <td colSpan={4} className="py-3 text-center text-muted-foreground">
              Tidak ada transaksi
            </td>
          </tr>
        )}
        {groups.map((g) => (
          <Fragment key={g.group}>
            <tr className="font-semibold">
              <td className={cell} />
              <td className={cell}>{g.group}</td>
              <td className={cell} />
              <td className={cell} />
            </tr>
            {g.rows.map((r, i) => (
              <tr key={r.id} className="border-b border-dotted border-foreground/20">
                <td className={cn(cell, 'text-center tabular-nums')}>{r.date ? Number(r.date.slice(8, 10)) : ''}</td>
                <td className={cell}>{r.description}</td>
                <td className={cn(cell, num)}>{money(r.amount)}</td>
                <td className={cn(cell, num)}>{i === g.rows.length - 1 ? money(g.total) : ''}</td>
              </tr>
            ))}
          </Fragment>
        ))}
      </tbody>
      <tfoot>
        <tr className="border-t border-foreground/60 font-semibold">
          <td className={cell} />
          <td className={cell}>{totalLabel}</td>
          <td className={cell} />
          <td className={cn(cell, num)}>{money(total)}</td>
        </tr>
      </tfoot>
    </table>
  )
}

/** Laporan keuangan bulanan rinci per transaksi, pemasukan & pengeluaran berdampingan (siap cetak). */
export default function MonthlyDetailPage() {
  const [month, setMonth] = useState(() => format(subMonths(new Date(), 1), 'yyyy-MM'))
  const [initials, setInitials] = useState(true)
  const [groupAllowance, setGroupAllowance] = useState(true)
  const [hideClaimant, setHideClaimant] = useState(true)
  const [cashAccountId, setCashAccountId] = useState('')
  const params = {
    month,
    cash_account_id: cashAccountId || undefined,
    initials: initials ? 1 : 0,
    group_allowance: groupAllowance ? 1 : 0,
    hide_claimant: hideClaimant ? 1 : 0,
  }

  const { data, isLoading } = useQuery({
    queryKey: ['reports', 'monthly-detail', params],
    queryFn: async () => (await api.get<MonthlyDetail>('/reports/monthly-detail', { params })).data,
  })

  const monthLabel = formatDate(`${month}-01`, 'MMMM yyyy')
  const monthName = formatDate(`${month}-01`, 'MMMM')
  const natal = data?.natal_accounts ?? []

  return (
    <>
      <ReportToolbar exportName="monthly-detail" exportParams={params} filename={`laporan-bulanan-detail-${month}.xlsx`}>
        <Field label="Bulan">
          <DateInput type="month" value={month} onChange={setMonth} />
        </Field>
        <CashAccountFilter value={cashAccountId} onChange={setCashAccountId} allLabel="Kas Umum (tanpa Kas Natal & dana khusus)" />
        <div className="flex flex-col justify-end gap-1 self-end pb-1 text-sm">
          <label className="flex items-center gap-2">
            <input type="checkbox" className="size-4 accent-primary" checked={initials} onChange={(e) => setInitials(e.target.checked)} />
            Tampilkan inisial pemberi (nomor/alias master)
          </label>
          <label className="flex items-center gap-2">
            <input type="checkbox" className="size-4 accent-primary" checked={groupAllowance} onChange={(e) => setGroupAllowance(e.target.checked)} />
            Gabungkan tunjangan & viatikum per kategori
          </label>
          <label className="flex items-center gap-2">
            <input type="checkbox" className="size-4 accent-primary" checked={hideClaimant} onChange={(e) => setHideClaimant(e.target.checked)} />
            Sembunyikan nama pengklaim
          </label>
        </div>
        <p className="self-center text-xs text-muted-foreground">Nama gereja & penandatangan diatur di menu Setting.</p>
      </ReportToolbar>

      <Card className="mx-auto w-full max-w-6xl print:max-w-none print:border-0 print:shadow-none print:ring-0">
        <CardContent className="grid gap-5 p-4 sm:p-8 print:p-0">
          {isLoading || !data ? (
            <Skeleton className="h-96" />
          ) : (
            <>
              <header className="text-center">
                <h2 className="text-lg font-bold uppercase tracking-wide">
                  Laporan Keuangan {data.header.church_name} – {monthLabel}
                </h2>
                {data.cash_account && <p className="font-semibold">{data.cash_account.name}</p>}
                <p className="text-xs text-muted-foreground print:text-foreground">
                  Periode {formatDate(data.period.start_date, 'd MMMM yyyy')} s/d {formatDate(data.period.end_date, 'd MMMM yyyy')}
                </p>
              </header>

              <div className="grid items-start gap-4 lg:grid-cols-2 print:grid-cols-2 print:gap-2">
                <Side title="Pemasukan" groups={data.income} total={data.total_income} totalLabel="Total Pemasukan" />
                <Side title="Pengeluaran" groups={data.expense} total={data.total_expense} totalLabel="Total Pengeluaran" />
              </div>

              <div className="grid gap-6 text-sm sm:grid-cols-2 print:grid-cols-2 print:text-[12px] break-inside-avoid">
                <table className="w-full max-w-sm">
                  <tbody>
                    <tr className="font-semibold">
                      <td className="py-1">Saldo Awal {monthName}</td>
                      <td className={num}>{money(data.opening_balance)}</td>
                    </tr>
                    <tr>
                      <td className="pt-3">Total Pemasukan</td>
                      <td className={cn(num, 'pt-3')}>{money(data.total_income)}</td>
                    </tr>
                    <tr>
                      <td>Total Pengeluaran</td>
                      <td className={num}>{money(data.total_expense)}</td>
                    </tr>
                    <tr className="border-t border-foreground/60 font-semibold">
                      <td className="py-1">Saldo Akhir {monthName}</td>
                      <td className={num}>{money(data.closing_balance)}</td>
                    </tr>
                    <tr className="text-xs text-muted-foreground print:text-foreground">
                      <td className="pt-2">{data.operational.net < 0 ? 'Defisit' : 'Surplus'} operasional</td>
                      <td className={cn(num, 'pt-2')}>{money(data.operational.net)}</td>
                    </tr>
                  </tbody>
                </table>

                {natal.map((a) => (
                  <table key={a.id} className="w-full max-w-sm self-start border border-foreground/60">
                    <tbody>
                      <tr className="border-b border-foreground/60">
                        <td colSpan={2} className="px-2 py-1 font-semibold">
                          {a.name}
                        </td>
                      </tr>
                      <tr>
                        <td className="px-2 pt-1">Saldo awal</td>
                        <td className={cn(num, 'pt-1')}>{money(a.opening_balance)}</td>
                      </tr>
                      <tr>
                        <td className="px-2">Masuk</td>
                        <td className={num}>{money(a.income)}</td>
                      </tr>
                      <tr>
                        <td className="px-2">Keluar</td>
                        <td className={num}>{money(a.expense)}</td>
                      </tr>
                      <tr className="border-t border-foreground/60 font-semibold">
                        <td className="px-2 py-1">Saldo akhir</td>
                        <td className={cn(num, 'py-1')}>{money(a.closing_balance)}</td>
                      </tr>
                    </tbody>
                  </table>
                ))}
              </div>

              <section className="mt-2 grid grid-cols-2 gap-8 text-center text-sm break-inside-avoid">
                <p className="col-span-2 text-right">{formatDate(data.period.end_date, 'd MMMM yyyy')}</p>
                {data.header.signers.map((s) => (
                  <div key={s.title} className="grid gap-16">
                    <p>{s.title}</p>
                    <p className="font-semibold underline underline-offset-4">{s.name || '( ............................ )'}</p>
                  </div>
                ))}
              </section>
            </>
          )}
        </CardContent>
      </Card>
    </>
  )
}
