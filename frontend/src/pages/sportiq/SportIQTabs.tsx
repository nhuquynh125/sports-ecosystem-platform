import { Activity, CalendarCheck2 } from 'lucide-react'
import { NavLink } from 'react-router-dom'
import { cn } from '@/lib/utils'

const TABS = [
  { to: '/sportiq', label: 'Overview', icon: Activity, end: true },
  { to: '/sportiq/plans', label: 'Training Plans', icon: CalendarCheck2, end: false },
] as const

export function SportIQTabs() {
  return (
    <nav aria-label="SportIQ sections" className="mb-6 flex gap-1 border-b">
      {TABS.map(({ to, label, icon: Icon, end }) => (
        <NavLink
          key={to}
          to={to}
          end={end}
          className={({ isActive }) =>
            cn(
              '-mb-px inline-flex items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-medium transition-colors',
              isActive
                ? 'border-primary text-primary'
                : 'border-transparent text-muted-foreground hover:border-border hover:text-foreground',
            )
          }
        >
          <Icon className="size-4" aria-hidden />
          {label}
        </NavLink>
      ))}
    </nav>
  )
}
