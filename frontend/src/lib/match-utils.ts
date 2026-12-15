import { formatDate } from '@/lib/utils'

export const LEVEL_VARIANT = { beginner: 'secondary', intermediate: 'success', advanced: 'warning', pro: 'highlight' } as const

export function formatWhen(date: string, time: string) {
  return `${date ? formatDate(`${date}T00:00:00`) : '—'}${time ? ` · ${time}` : ''}`
}
