// src/lib/scout.ts
import type { MetricDetail } from '@/api/scout'

/** The five radar axes -> backend metric keys. */
export const RADAR_AXES = [
  { key: 'sprint_100m_sec', label: 'Speed' },
  { key: 'endurance_level', label: 'Endurance' },
  { key: 'run_5km_min', label: 'Stamina (5 km)' },
  { key: 'vertical_jump_cm', label: 'Vertical jump' },
  { key: 'agility_sec', label: 'Agility' },
] as const

export function athleteName(p: { id: number; user: { full_name: string } | null }): string {
  return p.user?.full_name ?? `Athlete #${p.id}`
}

export function scoreVariant(score: number) {
  return score >= 75 ? 'success' : score >= 50 ? 'warning' : 'secondary'
}

export function formatMetric(value: number | null | undefined, unit: string): string {
  if (value === null || value === undefined) return '—'
  return `${Math.round(value * 100) / 100} ${unit}`.trim()
}

export function radarValuesFromMetrics(metrics: Record<string, MetricDetail>): (number | null)[] {
  return RADAR_AXES.map((axis) => metrics[axis.key]?.percentile ?? null)
}