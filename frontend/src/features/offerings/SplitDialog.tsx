import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Loader2, Split } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { api, errorMessage } from '@/lib/api'
import { formatDate, formatRupiah } from '@/lib/format'
import { cn } from '@/lib/utils'
import type { OfferingCandidate, OfferingLine, OfferingReport } from '@/types'
import { SECTIONS } from './utils'

/** Teks baris seperti di warta (sama dengan keterangan mutasi hasil pecahan di backend). */
const lineText = (l: Pick<OfferingLine, 'label' | 'name'>) => (l.label && l.name ? `${l.label} (${l.name})` : (l.label || l.name || ''))

const cents = (v: number) => Math.round(v * 100)

/** Saran awal: baris yang label-nya muncul di keterangan mutasi (mis. "Natal"), bila totalnya pas. */
function suggest(tx: OfferingCandidate, lines: OfferingLine[]): Set<number> {
  const text = `${tx.description ?? ''} ${tx.bank_description ?? ''}`.toLowerCase()
  const hits = lines.filter((l) => l.label && l.label.length >= 3 && text.includes(l.label.toLowerCase()))
  const total = hits.reduce((s, l) => s + l.amount, 0)
  return hits.length >= 2 && cents(total) === cents(tx.amount) ? new Set(hits.map((l) => l.id!)) : new Set()
}

export function SplitDialog({
  report,
  transaction,
  churchId,
  onOpenChange,
  onSplit,
}: {
  report: OfferingReport
  transaction: OfferingCandidate | null
  churchId: number | null
  onOpenChange: (open: boolean) => void
  onSplit: (fresh: OfferingReport, originalId: number, ids: number[]) => void
}) {
  return (
    <Dialog open={!!transaction} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-lg">
        {transaction && <SplitForm key={transaction.id} report={report} tx={transaction} churchId={churchId} onCancel={() => onOpenChange(false)} onSplit={onSplit} />}
      </DialogContent>
    </Dialog>
  )
}

function SplitForm({
  report,
  tx,
  churchId,
  onCancel,
  onSplit,
}: {
  report: OfferingReport
  tx: OfferingCandidate
  churchId: number | null
  onCancel: () => void
  onSplit: (fresh: OfferingReport, originalId: number, ids: number[]) => void
}) {
  const lines = (report.lines ?? []).filter(
    (l) => l.id && l.section !== 'pengeluaran' && (churchId === null || l.destination_cash_account_id === churchId),
  )
  const [chosen, setChosen] = useState<Set<number>>(() => suggest(tx, lines))
  const total = lines.filter((l) => chosen.has(l.id!)).reduce((s, l) => s + l.amount, 0)
  const diff = total - tx.amount
  const valid = chosen.size >= 2 && cents(diff) === 0

  const split = useMutation({
    mutationFn: async () =>
      (
        await api.post<{ transaction_ids: number[]; data: OfferingReport }>(`/offering-reports/${report.id}/transactions/${tx.id}/split`, {
          // Urut sesuai rekap agar nomor mutasi mengikuti urutan warta.
          line_ids: lines.filter((l) => chosen.has(l.id!)).map((l) => l.id),
        })
      ).data,
    onSuccess: (res) => {
      toast.success(`Mutasi dipecah menjadi ${res.transaction_ids.length} baris`)
      onSplit(res.data, tx.id, res.transaction_ids)
    },
    onError: (err) => toast.error(errorMessage(err)),
  })

  const toggle = (id: number) => {
    const next = new Set(chosen)
    if (next.has(id)) next.delete(id)
    else next.add(id)
    setChosen(next)
  }

  return (
    <>
      <DialogHeader>
        <DialogTitle>Pecah mutasi sesuai rekap</DialogTitle>
        <DialogDescription>
          {formatDate(tx.date, 'EEE, d MMM yyyy')} · {tx.bank_description ?? tx.description} · <b>{formatRupiah(tx.amount)}</b>
          <br />
          Pilih baris rekap yang termasuk mutasi ini. Tiap baris jadi satu mutasi dengan keterangan sesuai rekap; tanggal, kas, dan kategori tetap sama.
        </DialogDescription>
      </DialogHeader>

      <div className="grid max-h-[50vh] gap-3 overflow-y-auto pr-1">
        {SECTIONS.filter((s) => s.key !== 'pengeluaran').map((s) => {
          const rows = lines.filter((l) => l.section === s.key)
          if (rows.length === 0) return null
          return (
            <div key={s.key} className="grid gap-1">
              <p className="text-xs font-medium text-muted-foreground">{s.title}</p>
              {rows.map((l) => (
                <label key={l.id} className={cn('flex cursor-pointer items-center gap-2 rounded-md border px-2.5 py-1.5 text-sm', chosen.has(l.id!) && 'border-primary/40 bg-primary/5')}>
                  <input type="checkbox" className="size-4 accent-primary" checked={chosen.has(l.id!)} onChange={() => toggle(l.id!)} />
                  <span className="flex-1 truncate">{lineText(l)}</span>
                  <span className="tabular-nums">{formatRupiah(l.amount)}</span>
                </label>
              ))}
            </div>
          )
        })}
      </div>

      <div className="flex items-center justify-between rounded-md bg-muted/50 px-3 py-2 text-sm">
        <span>
          Dipilih {chosen.size} baris: <b className="tabular-nums">{formatRupiah(total)}</b> dari {formatRupiah(tx.amount)}
        </span>
        {cents(diff) !== 0 && chosen.size > 0 && (
          <span className={cn('tabular-nums', diff < 0 ? 'text-destructive' : 'text-warning')}>
            {diff > 0 ? '+' : ''}
            {formatRupiah(diff)}
          </span>
        )}
      </div>

      <DialogFooter>
        <Button variant="outline" onClick={onCancel}>
          Batal
        </Button>
        <Button disabled={!valid || split.isPending} onClick={() => split.mutate()}>
          {split.isPending ? <Loader2 className="animate-spin" /> : <Split />} Pecah
        </Button>
      </DialogFooter>
    </>
  )
}
