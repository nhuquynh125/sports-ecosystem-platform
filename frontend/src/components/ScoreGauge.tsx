// src/components/scout/ScoreGauge.tsx
import { cn } from '@/lib/utils'

export function ScoreGauge({ score, size = 160, className }: { score: number; size?: number; className?: string }) {
  const value = Math.min(100, Math.max(0, score))
  const r = 64
  const c = 2 * Math.PI * r
  const color = value >= 75 ? 'hsl(var(--success))' : value >= 50 ? 'hsl(var(--warning))' : 'hsl(var(--muted-foreground))'
  return (
    <div className={cn('relative inline-block', className)} style={{ width: size, height: size }}>
      <svg viewBox="0 0 160 160" className="size-full -rotate-90" role="img" aria-label={`Overall score ${value.toFixed(1)} out of 100`}>
        <circle cx="80" cy="80" r={r} fill="none" strokeWidth="14" style={{ stroke: 'hsl(var(--muted))' }} />
        <circle
          cx="80"
          cy="80"
          r={r}
          fill="none"
          strokeWidth="14"
          strokeLinecap="round"
          strokeDasharray={c}
          strokeDashoffset={c * (1 - value / 100)}
          style={{ stroke: color, transition: 'stroke-dashoffset 600ms ease-out' }}
        />
      </svg>
      <div className="absolute inset-0 flex flex-col items-center justify-center" aria-hidden>
        <span className="font-display text-4xl font-bold tabular-nums leading-none">{value.toFixed(1)}</span>
        <span className="mt-1 text-xs text-muted-foreground">of 100</span>
      </div>
    </div>
  )
}