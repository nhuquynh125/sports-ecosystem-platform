import { Scale } from 'lucide-react'
import { useSearchParams } from 'react-router-dom'
import { getErrorMessage } from '@/api/client'
import { useAthletes, useCompare, useSportOptions } from '@/api/scout'
import { RadarChart } from '@/components/scout/RadarChart'
import { ScoreGauge } from '@/components/scout/ScoreGauge'
import { EmptyState } from '@/components/shared/EmptyState'
import { Field } from '@/components/shared/Field'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Select } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { RADAR_AXES, athleteName, formatMetric } from '@/lib/scout'
import { cn } from '@/lib/utils'

const COLOR_A = 'hsl(var(--primary))'
const COLOR_B = 'hsl(var(--highlight))'

function parseId(value: string | null): number | null {
  const n = Number(value)
  return value && Number.isInteger(n) && n > 0 ? n : null
}

function delta(a: number | null, b: number | null): string {
  if (a === null || b === null) return '—'
  const d = Math.round((a - b) * 10) / 10
  return d > 0 ? `+${d}` : String(d)
}

export function ComparePage() {
  const [params, setParams] = useSearchParams()
  const a = parseId(params.get('a'))
  const b = parseId(params.get('b'))
  const sportId = parseId(params.get('sport'))

  const pool = useAthletes({ page_size: 100 })
  const sports = useSportOptions()
  const comparison = useCompare(a, b, sportId)

  function setParam(key: 'a' | 'b' | 'sport', value: string) {
    const next = new URLSearchParams(params)
    if (value) next.set(key, value)
    else next.delete(key)
    setParams(next, { replace: true })
  }

  const athletes = pool.data?.items ?? []
  const same = a !== null && a === b
  const data = comparison.data

  return (
    <>
      <PageHeader title="Compare athletes" description="Overlay two athletes against one common benchmark sport." />

      <Card className="mb-6">
        <CardContent className="grid gap-4 pt-5 md:grid-cols-3">
          <Field label="Athlete A" htmlFor="cmp-a">
            <Select id="cmp-a" value={a ?? ''} onChange={(e) => setParam('a', e.target.value)}>
              <option value="">Select an athlete…</option>
              {athletes.map((p) => (
                <option key={p.id} value={p.id} disabled={p.id === b}>{athleteName(p)}</option>
              ))}
            </Select>
          </Field>
          <Field label="Athlete B" htmlFor="cmp-b">
            <Select id="cmp-b" value={b ?? ''} onChange={(e) => setParam('b', e.target.value)}>
              <option value="">Select an athlete…</option>
              {athletes.map((p) => (
                <option key={p.id} value={p.id} disabled={p.id === a}>{athleteName(p)}</option>
              ))}
            </Select>
          </Field>
          <Field label="Benchmark sport" htmlFor="cmp-sport" hint="Default: best joint fit">
            <Select id="cmp-sport" value={sportId ?? ''} onChange={(e) => setParam('sport', e.target.value)}>
              <option value="">Automatic</option>
              {(sports.data ?? []).map((s) => (
                <option key={s.id} value={s.id}>{s.name}</option>
              ))}
            </Select>
          </Field>
        </CardContent>
      </Card>

      {a === null || b === null ? (
        <EmptyState icon={Scale} title="Pick two athletes" description="Choose Athlete A and Athlete B to see them side by side." />
      ) : same ? (
        <EmptyState icon={Scale} title="Choose two different athletes" />
      ) : comparison.isPending ? (
        <Skeleton className="h-96" />
      ) : comparison.isError || !data ? (
        <EmptyState icon={Scale} title="Could not compare" description={getErrorMessage(comparison.error)} />
      ) : (
        <>
          <div className="mb-6 grid gap-4 md:grid-cols-2">
            {(['a', 'b'] as const).map((side) => {
              const athlete = data.athletes[side]
              const color = side === 'a' ? COLOR_A : COLOR_B
              return (
                <Card key={side} style={{ borderTopColor: color, borderTopWidth: 4 }}>
                  <CardContent className="flex items-center gap-5 pt-5">
                    <ScoreGauge score={data.overall[side]} size={110} />
                    <div className="min-w-0 space-y-1">
                      <p className="truncate font-display text-2xl font-semibold">{athleteName(athlete)}</p>
                      <p className="text-sm text-muted-foreground">Age {athlete.age}</p>
                      {data.overall.winner === side && <Badge variant="success">Higher overall</Badge>}
                      {data.overall.winner === 'tie' && <Badge variant="secondary">Tie</Badge>}
                    </div>
                  </CardContent>
                </Card>
              )
            })}
          </div>

          <div className="grid gap-6 lg:grid-cols-2">
            <Card>
              <CardHeader><CardTitle>Percentile overlay · {data.benchmark_sport.name}</CardTitle></CardHeader>
              <CardContent>
                <RadarChart
                  axes={RADAR_AXES}
                  series={[
                    {
                      name: athleteName(data.athletes.a),
                      color: COLOR_A,
                      values: RADAR_AXES.map((ax) => data.metrics.find((m) => m.metric === ax.key)?.a.percentile ?? null),
                    },
                    {
                      name: athleteName(data.athletes.b),
                      color: COLOR_B,
                      values: RADAR_AXES.map((ax) => data.metrics.find((m) => m.metric === ax.key)?.b.percentile ?? null),
                    },
                  ]}
                />
              </CardContent>
            </Card>

            <Card>
              <CardHeader><CardTitle>Metric deltas</CardTitle></CardHeader>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Metric</TableHead>
                    <TableHead>A</TableHead>
                    <TableHead>B</TableHead>
                    <TableHead className="text-right" title="Percentile points, A minus B">Δ pts</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {data.metrics.map((m) => (
                    <TableRow key={m.metric}>
                      <TableCell className="font-medium">{m.label}</TableCell>
                      <TableCell className={cn('tabular-nums', m.winner === 'a' && 'font-semibold text-primary')}>
                        {formatMetric(m.a.value, m.unit)}
                        {m.a.percentile !== null && <span className="ml-1 text-xs text-muted-foreground">P{Math.round(m.a.percentile)}</span>}
                      </TableCell>
                      <TableCell className={cn('tabular-nums', m.winner === 'b' && 'font-semibold text-highlight')}>
                        {formatMetric(m.b.value, m.unit)}
                        {m.b.percentile !== null && <span className="ml-1 text-xs text-muted-foreground">P{Math.round(m.b.percentile)}</span>}
                      </TableCell>
                      <TableCell className="text-right tabular-nums">{delta(m.a.percentile, m.b.percentile)}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </Card>
          </div>
        </>
      )}
    </>
  )
}