import { Trash2 } from 'lucide-react'
import { useState } from 'react'
import { getErrorMessage } from '@/api/client'
import { WORKOUT_TYPES, formatMinutes, formatPace, useDeleteWorkout, useWorkouts, type Workout, type WorkoutType } from '@/api/sportiq'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { ConfirmDialog } from '@/components/shared/Modal'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Select } from '@/components/ui/select'
import { toast } from '@/lib/toast'
import { formatDate } from '@/lib/utils'

const PAGE_SIZE = 10

export function WorkoutHistory({ sportId }: { sportId?: number }) {
  const [type, setType] = useState<WorkoutType | ''>('')
  const [page, setPage] = useState(1)
  const [target, setTarget] = useState<Workout | null>(null)
  const query = useWorkouts({ sport_id: sportId, workout_type: type || undefined, page, page_size: PAGE_SIZE })
  const remove = useDeleteWorkout()

  const columns: DataTableColumn<Workout>[] = [
    { id: 'date', header: 'Date', cell: (w) => <span className="whitespace-nowrap">{formatDate(`${w.workout_date}T00:00:00`)}</span> },
    { id: 'sport', header: 'Sport', cell: (w) => w.sport?.name ?? '—' },
    {
      id: 'type',
      header: 'Type',
      cell: (w) => (
        <Badge variant="outline" className="capitalize">
          {w.workout_type}
        </Badge>
      ),
    },
    { id: 'duration', header: 'Duration', cell: (w) => <span className="tabular-nums">{formatMinutes(w.duration_minutes)}</span> },
    { id: 'distance', header: 'Distance', cell: (w) => <span className="tabular-nums">{w.distance_km != null ? `${w.distance_km} km` : '—'}</span> },
    { id: 'pace', header: 'Pace', cell: (w) => <span className="tabular-nums">{w.pace_min_per_km != null ? `${formatPace(w.pace_min_per_km)} /km` : '—'}</span> },
    { id: 'notes', header: 'Notes', cell: (w) => <span className="line-clamp-1 max-w-[200px] text-muted-foreground">{w.notes ?? ''}</span> },
    {
      id: 'actions',
      header: <span className="sr-only">Actions</span>,
      className: 'text-right',
      cell: (w) => (
        <Button
          variant="ghost"
          size="icon"
          className="text-destructive hover:text-destructive"
          onClick={() => setTarget(w)}
          aria-label={`Delete workout on ${w.workout_date}`}
        >
          <Trash2 aria-hidden />
        </Button>
      ),
    },
  ]

  return (
    <>
      <DataTable
        caption="Workout history"
        columns={columns}
        data={query.data?.items ?? []}
        getRowId={(w) => w.id}
        isLoading={query.isPending}
        isFetching={query.isFetching}
        error={query.isError && !query.data ? getErrorMessage(query.error) : null}
        onRetry={() => void query.refetch()}
        filters={
          <Select
            value={type}
            onChange={(e) => {
              setType(e.target.value as WorkoutType | '')
              setPage(1)
            }}
            aria-label="Filter by workout type"
            className="w-[160px]"
          >
            <option value="">All types</option>
            {WORKOUT_TYPES.map((t) => (
              <option key={t} value={t} className="capitalize">
                {t}
              </option>
            ))}
          </Select>
        }
        pagination={{ page, pageSize: PAGE_SIZE, total: query.data?.total ?? 0, onPageChange: setPage }}
        emptyTitle="No workouts found"
        emptyDescription="Log a workout or change the filters."
      />
      <ConfirmDialog
        open={target !== null}
        onOpenChange={(open) => !open && setTarget(null)}
        title="Delete this workout?"
        description="Your KPIs, charts and goal progress will be recalculated."
        confirmLabel="Delete"
        destructive
        loading={remove.isPending}
        onConfirm={() => {
          if (!target) return
          remove.mutate(target.id, {
            onSuccess: () => {
              toast.success('Workout deleted')
              setTarget(null)
            },
            onError: () => setTarget(null),
          })
        }}
      />
    </>
  )
}