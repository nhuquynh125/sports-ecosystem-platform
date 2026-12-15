import { Radar, Scale } from 'lucide-react'
import { Link, useParams } from 'react-router-dom'
import { getErrorMessage } from '@/api/client'
import { useReport, type MetricRow } from '@/api/scout'
import { RadarChart } from '@/components/scout/RadarChart'
import { ScoreGauge } from '@/components/scout/ScoreGauge'
import { EmptyState } from '@/components/shared/EmptyState'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { RADAR_AXES, athleteName, formatMetric, radarValuesFromMetrics } from '@/lib/scout'

function MetricBadges({ rows, variant, empty }: { rows: MetricRow[]; variant: 'success' | 'destructive'; empty: string }) {
  if (rows.length === 0) return <p className="text-sm text-muted-foreground">{empty}</p>
  return (
    <div className="flex flex-wrap gap-1.5">
      {rows.map((row) => (
        <Badge key={row.metric} variant={variant}>
          {row.label} · P{Math.round(row.percentile)}
        </Badge>
      ))}
    </div>
  )
}

export function ReportPage() {
  const { id } = useParams<{ id: string }>()
  const profileId = Number(id)
  const query = useReport(Number.isFinite(profileId) ? profileId : null)

  if (query.isPending) {
    return (
      <div className="space-y-4">
        <Skeleton className="h-10 w-1/2" />
        <div className="grid gap-4 lg:grid-cols-2">
          <Skeleton className="h-72" />
          <Skeleton className="h-72" />
        </div>
      </div>
    )
  }

  if (query.isError) {
    return (
      <EmptyState
        icon={Radar}
        title="Could not load the report"
        description={getErrorMessage(query.error)}
        action={<Button asChild><Link to="/scout/evaluate">New evaluation</Link></Button>}
      />
    )
  }

  const report = query.data
  const metrics = report.percentile_breakdown.metrics
  const sport = report.benchmark_sport ?? report.percentile_breakdown.benchmark_sport

  return (
    <>
      <PageHeader
        title={report.athlete ? athleteName(report.athlete) : 'Scouting report'}
        description={`Benchmarked against ${sport.name} · ${report.percentile_breakdown.metrics_evaluated} metrics evaluated`}
        actions={
          <>
            <Button asChild variant="outline">
              <Link to={`/scout/compare?a=${report.athlete_profile_id}`}>
                <Scale aria-hidden />
                Compare
              </Link>
            </Button>
            <Button asChild>
              <Link to="/scout/evaluate">New evaluation</Link>
            </Button>
          </>
        }
      />

      <div className="grid gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
        <Card>
          <CardHeader>
            <CardTitle>Overall score</CardTitle>
            <CardDescription>Weighted percentile vs. the {sport.name} benchmark</CardDescription>
          </CardHeader>
          <CardContent className="space-y-5">
            <div className="flex justify-center"><ScoreGauge score={report.overall_score} /></div>
            <div>
              <h3 className="mb-2 font-sans text-sm font-semibold">Strengths</h3>
              <MetricBadges rows={report.strengths} variant="success" empty="No standout strengths (≥ 75th percentile) yet." />
            </div>
            <div>
              <h3 className="mb-2 font-sans text-sm font-semibold">Weaknesses</h3>
              <MetricBadges rows={report.weaknesses} variant="destructive" empty="No clear weaknesses (≤ 40th percentile)." />
            </div>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Percentile profile</CardTitle>
            <CardDescription>0–100, higher is always better (timed tests are inverted)</CardDescription>
          </CardHeader>
          <CardContent>
            <RadarChart
              axes={RADAR_AXES}
              series={[{ name: athleteName(report.athlete ?? { id: report.athlete_profile_id, user: null }), values: radarValuesFromMetrics(metrics), color: 'hsl(var(--primary))' }]}
            />
          </CardContent>
        </Card>
      </div>

      <section className="mt-6" aria-labelledby="rec-heading">
        <h2 id="rec-heading" className="mb-3 text-2xl font-semibold">Recommended sports</h2>
        {report.recommended_sports.length === 0 ? (
          <p className="text-sm text-muted-foreground">No recommendations available.</p>
        ) : (
          <div className="grid gap-4 md:grid-cols-3">
            {report.recommended_sports.slice(0, 3).map((rec, index) => (
              <Card key={rec.sport_id}>
                <CardContent className="space-y-3 pt-5">
                  <div className="flex items-start justify-between gap-2">
                    <div>
                      <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">#{index + 1} match</p>
                      <p className="font-display text-2xl font-semibold">{rec.name}</p>
                    </div>
                    <Badge variant={index === 0 ? 'highlight' : 'secondary'} className="tabular-nums">
                      {Math.round(rec.confidence)}%
                    </Badge>
                  </div>
                  <div
                    className="h-2 overflow-hidden rounded-full bg-muted"
                    role="progressbar"
                    aria-label={`${rec.name} match confidence`}
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-valuenow={Math.round(rec.confidence)}
                  >
                    <div className="h-full rounded-full bg-primary" style={{ width: `${Math.min(100, rec.confidence)}%` }} />
                  </div>
                  <p className="text-xs text-muted-foreground">{rec.neighbors} of 5 nearest reference athletes</p>
                </CardContent>
              </Card>
            ))}
          </div>
        )}
      </section>

      <Card className="mt-6">
        <CardHeader><CardTitle>Metric breakdown</CardTitle></CardHeader>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>Metric</TableHead>
              <TableHead>Result</TableHead>
              <TableHead className="w-[40%]">Percentile</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {Object.entries(metrics).map(([key, m]) => (
              <TableRow key={key}>
                <TableCell className="font-medium">{m.label}</TableCell>
                <TableCell className="tabular-nums">{formatMetric(m.value, m.unit)}</TableCell>
                <TableCell>
                  <div className="flex items-center gap-3">
                    <div className="h-2 flex-1 overflow-hidden rounded-full bg-muted" aria-hidden>
                      <div className="h-full rounded-full bg-primary" style={{ width: `${m.percentile}%` }} />
                    </div>
                    <span className="w-10 text-right text-sm tabular-nums">{Math.round(m.percentile)}</span>
                  </div>
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </Card>

      <p className="mt-4 text-xs text-muted-foreground">AI-generated and advisory only. Scores compare the athlete with amateur benchmarks, not with a medical or selection decision.</p>
    </>
  )
}