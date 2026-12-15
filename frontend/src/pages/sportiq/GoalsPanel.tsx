import { zodResolver } from '@hookform/resolvers/zod'
import { Plus, Target } from 'lucide-react'
import { useState } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { z } from 'zod'
import { getErrorMessage } from '@/api/client'
import { GOAL_METRICS, GOAL_METRIC_META, localDate, useCreateGoal, type Goal, type GoalMetric, type useGoals } from '@/api/sportiq'
import type { Sport } from '@/api/types'
import { EmptyState } from '@/components/shared/EmptyState'
import { Field } from '@/components/shared/Field'
import { FormAlert } from '@/components/shared/FormAlert'
import { Modal, ModalActions } from '@/components/shared/Modal'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { fieldA11y } from '@/lib/field'
import { applyApiErrors } from '@/lib/forms'
import { toast } from '@/lib/toast'
import { cn, formatDate } from '@/lib/utils'

const STATUS_VARIANT = { active: 'secondary', completed: 'success', expired: 'destructive' } as const

function GoalItem({ goal }: { goal: Goal }) {
  const meta = GOAL_METRIC_META[goal.target_metric]
  const pct = Math.min(100, Math.max(0, Math.round(goal.progress_pct)))
  const lower = goal.target_metric === 'target_pace'
  return (
    <li className="space-y-2 rounded-lg border p-3">
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="truncate text-sm font-semibold">{goal.title}</p>
          <p className="text-xs text-muted-foreground">
            {goal.sport?.name ?? 'Sport'} · {meta.label} · due {formatDate(`${goal.deadline}T00:00:00`)}
          </p>
        </div>
        <Badge variant={STATUS_VARIANT[goal.status]} className="shrink-0 capitalize">
          {goal.status}
        </Badge>
      </div>
      <div
        className="h-2 overflow-hidden rounded-full bg-muted"
        role="progressbar"
        aria-label={goal.title}
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={pct}
      >
        <div
          className={cn('h-full rounded-full', goal.status === 'completed' ? 'bg-success' : goal.status === 'expired' ? 'bg-destructive' : 'bg-primary')}
          style={{ width: `${pct}%` }}
        />
      </div>
      <p className="flex justify-between text-xs text-muted-foreground">
        <span className="tabular-nums">
          {goal.current_value > 0 ? goal.current_value : '—'} {lower ? '(best) ' : ''}/ {goal.target_value} {meta.unit}
        </span>
        <span className="tabular-nums">{pct}%</span>
      </p>
    </li>
  )
}

const schema = z.object({
  sport_id: z.string().min(1, 'Choose a sport'),
  title: z.string().trim().min(2, 'At least 2 characters').max(150, 'At most 150 characters'),
  target_metric: z.enum(GOAL_METRICS),
  target_value: z.string().refine((v) => Number(v) > 0 && Number(v) <= 100000, 'Enter a number above 0'),
  deadline: z
    .string()
    .min(1, 'Pick a deadline')
    .refine((v) => v >= localDate(), 'Deadline cannot be in the past'),
})
type FormValues = z.infer<typeof schema>
const SERVER_FIELDS = ['sport_id', 'title', 'target_metric', 'target_value', 'deadline'] as const

function GoalForm({ sports, defaultSportId, onDone }: { sports: Sport[]; defaultSportId?: number; onDone: () => void }) {
  const create = useCreateGoal()
  const [formError, setFormError] = useState<string | null>(null)
  const {
    register,
    control,
    handleSubmit,
    setError,
    formState: { errors },
  } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: {
      sport_id: defaultSportId ? String(defaultSportId) : '',
      title: '',
      target_metric: 'distance_km',
      target_value: '',
      deadline: localDate(30),
    },
  })
  const metric = useWatch({ control, name: 'target_metric' }) as GoalMetric
  const meta = GOAL_METRIC_META[metric]

  function onSubmit(v: FormValues) {
    setFormError(null)
    create.mutate(
      {
        sport_id: Number(v.sport_id),
        title: v.title,
        target_metric: v.target_metric,
        target_value: Number(v.target_value),
        deadline: v.deadline,
      },
      {
        onSuccess: () => {
          toast.success('Goal created')
          onDone()
        },
        onError: (error) => setFormError(applyApiErrors(error, setError, SERVER_FIELDS)),
      },
    )
  }

  return (
    <form onSubmit={handleSubmit(onSubmit)} noValidate className="space-y-4">
      <FormAlert message={formError} />
      <Field label="Title" htmlFor="g-title" error={errors.title?.message} required>
        <Input {...register('title')} {...fieldA11y('g-title', errors.title?.message)} placeholder="Run 50 km this month" />
      </Field>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Sport" htmlFor="g-sport" error={errors.sport_id?.message} required>
          <Select {...register('sport_id')} {...fieldA11y('g-sport', errors.sport_id?.message)}>
            <option value="">Select a sport…</option>
            {sports.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Metric" htmlFor="g-metric" error={errors.target_metric?.message} hint={meta.hint} required>
          <Select {...register('target_metric')} {...fieldA11y('g-metric', errors.target_metric?.message, 'hint')}>
            {GOAL_METRICS.map((m) => (
              <option key={m} value={m}>
                {GOAL_METRIC_META[m].label}
              </option>
            ))}
          </Select>
        </Field>
        <Field label={`Target (${meta.unit})`} htmlFor="g-target" error={errors.target_value?.message} required>
          <Input inputMode="decimal" {...register('target_value')} {...fieldA11y('g-target', errors.target_value?.message)} />
        </Field>
        <Field label="Deadline" htmlFor="g-deadline" error={errors.deadline?.message} required>
          <Input type="date" min={localDate()} {...register('deadline')} {...fieldA11y('g-deadline', errors.deadline?.message)} />
        </Field>
      </div>
      <ModalActions>
        <Button type="button" variant="outline" onClick={onDone} disabled={create.isPending}>
          Cancel
        </Button>
        <Button type="submit" loading={create.isPending}>
          Create goal
        </Button>
      </ModalActions>
    </form>
  )
}

export function CreateGoalModal({
  open,
  onOpenChange,
  sports,
  defaultSportId,
}: {
  open: boolean
  onOpenChange: (open: boolean) => void
  sports: Sport[]
  defaultSportId?: number
}) {
  return (
    <Modal open={open} onOpenChange={onOpenChange} title="New goal" description="Progress is calculated from your logged workouts." size="md">
      <GoalForm sports={sports} defaultSportId={defaultSportId} onDone={() => onOpenChange(false)} />
    </Modal>
  )
}

export function GoalsPanel({ query, onCreate }: { query: ReturnType<typeof useGoals>; onCreate: () => void }) {
  const goals = query.data?.items ?? []
  return (
    <Card>
      <CardHeader className="flex-row items-center justify-between space-y-0">
        <CardTitle className="flex items-center gap-2">
          <Target className="size-5 text-primary" aria-hidden />
          Goals
        </CardTitle>
        <Button size="sm" onClick={onCreate}>
          <Plus aria-hidden />
          New goal
        </Button>
      </CardHeader>
      <CardContent>
        {query.isPending ? (
          <div className="space-y-3">
            <Skeleton className="h-20" />
            <Skeleton className="h-20" />
          </div>
        ) : query.isError ? (
          <EmptyState
            icon={Target}
            title="Could not load goals"
            description={getErrorMessage(query.error)}
            action={<Button variant="outline" onClick={() => void query.refetch()}>Try again</Button>}
          />
        ) : goals.length === 0 ? (
          <EmptyState icon={Target} title="No goals yet" description="Set a distance, pace or consistency target to track." />
        ) : (
          <ul className="space-y-3">
            {goals.map((g) => (
              <GoalItem key={g.id} goal={g} />
            ))}
          </ul>
        )}
      </CardContent>
    </Card>
  )
}