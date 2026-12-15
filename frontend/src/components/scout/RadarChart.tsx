// src/components/scout/RadarChart.tsx
import { cn } from '@/lib/utils'

export interface RadarSeries {
  name: string
  /** One percentile (0-100) per axis; null = not measured. */
  values: (number | null)[]
  color: string
}

const W = 460
const H = 340
const CX = W / 2
const CY = H / 2 + 4
const R = 108
const RINGS = [25, 50, 75, 100]

function point(index: number, count: number, pct: number) {
  const angle = (index / count) * Math.PI * 2 - Math.PI / 2
  const r = (R * Math.min(100, Math.max(0, pct))) / 100
  return { x: CX + r * Math.cos(angle), y: CY + r * Math.sin(angle), cos: Math.cos(angle), sin: Math.sin(angle) }
}

export function RadarChart({
  axes,
  series,
  className,
}: {
  axes: readonly { key: string; label: string }[]
  series: RadarSeries[]
  className?: string
}) {
  const n = axes.length
  const summary = series
    .map((s) => `${s.name}: ${axes.map((a, i) => `${a.label} ${Math.round(s.values[i] ?? 0)}`).join(', ')}`)
    .join('. ')

  return (
    <figure className={cn('w-full', className)}>
      <svg viewBox={`0 0 ${W} ${H}`} role="img" aria-label={`Radar chart of percentiles. ${summary}`} className="mx-auto h-auto w-full max-w-xl">
        {RINGS.map((ring) => (
          <polygon
            key={ring}
            points={axes.map((_, i) => { const p = point(i, n, ring); return `${p.x},${p.y}` }).join(' ')}
            style={{ fill: ring === 100 ? 'hsl(var(--muted) / 0.5)' : 'none', stroke: 'hsl(var(--border))', strokeWidth: 1 }}
          />
        ))}
        {axes.map((axis, i) => {
          const end = point(i, n, 100)
          const label = point(i, n, 100 + 18)
          const anchor = label.cos > 0.3 ? 'start' : label.cos < -0.3 ? 'end' : 'middle'
          return (
            <g key={axis.key}>
              <line x1={CX} y1={CY} x2={end.x} y2={end.y} style={{ stroke: 'hsl(var(--border))', strokeWidth: 1 }} />
              <text
                x={label.x}
                y={label.y + (label.sin > 0.5 ? 8 : label.sin < -0.5 ? -2 : 4)}
                textAnchor={anchor}
                fontSize={12}
                style={{ fill: 'hsl(var(--foreground))', fontWeight: 500 }}
              >
                {axis.label}
              </text>
            </g>
          )
        })}
        {series.map((s) => (
          <g key={s.name}>
            <polygon
              points={axes.map((_, i) => { const p = point(i, n, s.values[i] ?? 0); return `${p.x},${p.y}` }).join(' ')}
              style={{ fill: s.color, fillOpacity: 0.2, stroke: s.color, strokeWidth: 2, strokeLinejoin: 'round' }}
            />
            {axes.map((axis, i) => {
              const v = s.values[i]
              if (v === null || v === undefined) return null
              const p = point(i, n, v)
              return <circle key={axis.key} cx={p.x} cy={p.y} r={3.5} style={{ fill: s.color }} />
            })}
          </g>
        ))}
      </svg>

      {series.length > 1 && (
        <figcaption className="mt-2 flex flex-wrap justify-center gap-x-5 gap-y-1 text-sm">
          {series.map((s) => (
            <span key={s.name} className="inline-flex items-center gap-2">
              <span className="size-3 rounded-sm" style={{ backgroundColor: s.color }} aria-hidden />
              {s.name}
            </span>
          ))}
        </figcaption>
      )}

      <table className="sr-only">
        <caption>Percentile by metric</caption>
        <thead>
          <tr>
            <th>Metric</th>
            {series.map((s) => <th key={s.name}>{s.name}</th>)}
          </tr>
        </thead>
        <tbody>
          {axes.map((axis, i) => (
            <tr key={axis.key}>
              <th>{axis.label}</th>
              {series.map((s) => <td key={s.name}>{s.values[i] === null || s.values[i] === undefined ? 'n/a' : Math.round(s.values[i]!)}</td>)}
            </tr>
          ))}
        </tbody>
      </table>
    </figure>
  )
}