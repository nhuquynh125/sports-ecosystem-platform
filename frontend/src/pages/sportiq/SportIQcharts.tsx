import { useState } from 'react'
import { formatMinutes, formatPace, type PaceTrendPoint, type WeeklyVolume } from '@/api/sportiq'
import { cn } from '@/lib/utils'

const W = 640
const H = 240
const PAD = { l: 48, r: 16, t: 16, b: 30 }
const INNER_W = W - PAD.l - PAD.r
const INNER_H = H - PAD.t - PAD.b

function shortDate(iso: string) {
  return iso.slice(5).replace('-', '/')
}

function Empty({ text }: { text: string }) {
  return <p className="flex h-48 items-center justify-center text-sm text-muted-foreground">{text}</p>
}

export function PaceChart({ points }: { points: PaceTrendPoint[] }) {
  const data = points.filter((p): p is PaceTrendPoint & { pace_min_per_km: number } => p.pace_min_per_km != null)
  if (data.length === 0) return <Empty text="Log a run with a distance to see your pace trend." />

  const values = data.map((p) => p.pace_min_per_km)
  let lo = Math.min(...values)
  let hi = Math.max(...values)
  if (hi - lo < 0.2) {
    lo -= 0.5
    hi += 0.5
  } else {
    const pad = (hi - lo) * 0.15
    lo -= pad
    hi += pad
  }
  const x = (i: number) => PAD.l + (data.length === 1 ? INNER_W / 2 : (i * INNER_W) / (data.length - 1))
  // Faster (lower) pace is drawn higher, so an upward line means improvement.
  const y = (v: number) => PAD.t + ((v - lo) / (hi - lo)) * INNER_H
  const line = data.map((p, i) => `${i === 0 ? 'M' : 'L'}${x(i).toFixed(1)},${y(p.pace_min_per_km).toFixed(1)}`).join(' ')
  const area = `${line} L${x(data.length - 1).toFixed(1)},${PAD.t + INNER_H} L${x(0).toFixed(1)},${PAD.t + INNER_H} Z`
  const ticks = [lo, (lo + hi) / 2, hi]

  return (
    <svg viewBox={`0 0 ${W} ${H}`} className="h-auto w-full text-muted-foreground" role="img" aria-label="Pace progression chart">
      {ticks.map((t) => (
        <g key={t}>
          <line x1={PAD.l} x2={W - PAD.r} y1={y(t)} y2={y(t)} stroke="hsl(var(--border))" />
          <text x={PAD.l - 6} y={y(t) + 4} textAnchor="end" fontSize="11" fill="currentColor">
            {formatPace(t)}
          </text>
        </g>
      ))}
      <path d={area} fill="hsl(var(--primary) / 0.12)" />
      <path d={line} fill="none" stroke="hsl(var(--primary))" strokeWidth="2" strokeLinejoin="round" />
      {data.map((p, i) => (
        <circle key={p.workout_id} cx={x(i)} cy={y(p.pace_min_per_km)} r="3.5" fill="hsl(var(--primary))">
          <title>{`${p.date} · ${formatPace(p.pace_min_per_km)} min/km · ${p.distance_km} km (${p.workout_type})`}</title>
        </circle>
      ))}
      <text x={PAD.l} y={H - 8} fontSize="11" fill="currentColor">
        {shortDate(data[0]!.date)}
      </text>
      <text x={W - PAD.r} y={H - 8} textAnchor="end" fontSize="11" fill="currentColor">
        {shortDate(data[data.length - 1]!.date)}
      </text>
    </svg>
  )
}

type Metric = 'distance_km' | 'duration_minutes'

export function VolumeChart({ weeks }: { weeks: WeeklyVolume[] }) {
  const [metric, setMetric] = useState<Metric>('distance_km')
  const hasData = weeks.some((w) => w.sessions > 0)
  const max = Math.max(...weeks.map((w) => w[metric]), 1)
  const slot = weeks.length > 0 ? INNER_W / weeks.length : INNER_W
  const barW = Math.min(44, slot * 0.6)
  const fmt = (v: number) => (metric === 'distance_km' ? `${Math.round(v * 10) / 10} km` : formatMinutes(v))

  return (
    <div>
      <div className="mb-2 flex justify-end gap-1" role="group" aria-label="Volume metric">
        {(['distance_km', 'duration_minutes'] as const).map((m) => (
          <button
            key={m}
            type="button"
            onClick={() => setMetric(m)}
            aria-pressed={metric === m}
            className={cn(
              'rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
              metric === m ? 'bg-primary text-primary-foreground' : 'bg-secondary text-secondary-foreground hover:bg-secondary/80',
            )}
          >
            {m === 'distance_km' ? 'Distance' : 'Duration'}
          </button>
        ))}
      </div>
      {!hasData ? (
        <Empty text="No training logged in the last 8 weeks." />
      ) : (
        <svg viewBox={`0 0 ${W} ${H}`} className="h-auto w-full text-muted-foreground" role="img" aria-label="Weekly training volume chart">
          {[0, 0.5, 1].map((f) => (
            <g key={f}>
              <line x1={PAD.l} x2={W - PAD.r} y1={PAD.t + INNER_H * (1 - f)} y2={PAD.t + INNER_H * (1 - f)} stroke="hsl(var(--border))" />
              <text x={PAD.l - 6} y={PAD.t + INNER_H * (1 - f) + 4} textAnchor="end" fontSize="11" fill="currentColor">
                {metric === 'distance_km' ? Math.round(max * f * 10) / 10 : Math.round(max * f)}
              </text>
            </g>
          ))}
          {weeks.map((w, i) => {
            const h = (w[metric] / max) * INNER_H
            const cx = PAD.l + slot * i + slot / 2
            return (
              <g key={w.week_start}>
                <rect x={cx - barW / 2} y={PAD.t + INNER_H - h} width={barW} height={Math.max(h, 0)} rx="3" fill="hsl(var(--primary))">
                  <title>{`Week of ${w.week_start}: ${fmt(w[metric])} · ${w.sessions} session${w.sessions === 1 ? '' : 's'}`}</title>
                </rect>
                <text x={cx} y={H - 8} textAnchor="middle" fontSize="11" fill="currentColor">
                  {shortDate(w.week_start)}
                </text>
              </g>
            )
          })}
        </svg>
      )}
    </div>
  )
}