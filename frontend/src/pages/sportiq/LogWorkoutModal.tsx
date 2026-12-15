import { zodResolver } from '@hookform/resolvers/zod'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { z } from 'zod'
import { WORKOUT_TYPES, localDate, useCreateWorkout } from '@/api/sportiq'
import type { Sport } from '@/api/types'
import { Field } from '@/components/shared/Field'
import { FormAlert } from '@/components/shared/FormAlert'
import { Modal, ModalActions } from '@/components/shared/Modal'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { fieldA11y } from '@/lib/field'
import { applyApiErrors } from '@/lib/forms'
import { toast } from '@/lib/toast'

const schema = z.object({
  sport_id: z.string().min(1, 'Choose a sport'),
  workout_date: z
    .string()
    .min(1, 'Pick a date')
    .refine((v) => v <= localDate(), 'Date cannot be in the future'),
  workout_type: z.enum(WORKOUT_TYPES),
  duration_minutes: z.string().refine((v) => /^\d+$/.test(v) && Number(v) >= 1 && Number(v) <= 1440, 'Between 1 and 1440 minutes'),
  distance_km: z
    .string()
    .trim()
    .refine((v) => v === '' || (Number(v) > 0 && Number(v) <= 1000), 'Between 0 and 1000 km'),
  notes: z.string().trim().max(2000, 'At most 2000 characters'),
})
type FormValues = z.infer<typeof schema>
const SERVER_FIELDS = ['sport_id', 'workout_date', 'workout_type', 'duration_minutes', 'distance_km', 'notes'] as const

function WorkoutForm({ sports, defaultSportId, onDone }: { sports: Sport[]; defaultSportId?: number; onDone: () => void }) {
  const create = useCreateWorkout()
  const [formError, setFormError] = useState<string | null>(null)
  const {
    register,
    handleSubmit,
    setError,
    formState: { errors },
  } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: {
      sport_id: defaultSportId ? String(defaultSportId) : '',
      workout_date: localDate(),
      workout_type: 'easy',
      duration_minutes: '',
      distance_km: '',
      notes: '',
    },
  })

  function onSubmit(v: FormValues) {
    setFormError(null)
    create.mutate(
      {
        sport_id: Number(v.sport_id),
        workout_date: v.workout_date,
        workout_type: v.workout_type,
        duration_minutes: Number(v.duration_minutes),
        distance_km: v.distance_km === '' ? null : Number(v.distance_km),
        notes: v.notes || null,
      },
      {
        onSuccess: () => {
          toast.success('Workout logged')
          onDone()
        },
        onError: (error) => setFormError(applyApiErrors(error, setError, SERVER_FIELDS)),
      },
    )
  }

  return (
    <form onSubmit={handleSubmit(onSubmit)} noValidate className="space-y-4">
      <FormAlert message={formError} />
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Sport" htmlFor="w-sport" error={errors.sport_id?.message} required>
          <Select {...register('sport_id')} {...fieldA11y('w-sport', errors.sport_id?.message)}>
            <option value="">Select a sport…</option>
            {sports.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Type" htmlFor="w-type" error={errors.workout_type?.message} required>
          <Select {...register('workout_type')} {...fieldA11y('w-type', errors.workout_type?.message)}>
            {WORKOUT_TYPES.map((t) => (
              <option key={t} value={t}>
                {t[0]!.toUpperCase() + t.slice(1)}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Date" htmlFor="w-date" error={errors.workout_date?.message} required>
          <Input type="date" max={localDate()} {...register('workout_date')} {...fieldA11y('w-date', errors.workout_date?.message)} />
        </Field>
        <Field label="Duration (min)" htmlFor="w-duration" error={errors.duration_minutes?.message} required>
          <Input inputMode="numeric" {...register('duration_minutes')} {...fieldA11y('w-duration', errors.duration_minutes?.message)} />
        </Field>
        <Field label="Distance (km)" htmlFor="w-distance" error={errors.distance_km?.message} hint="Leave empty for strength sessions">
          <Input inputMode="decimal" {...register('distance_km')} {...fieldA11y('w-distance', errors.distance_km?.message, 'hint')} />
        </Field>
      </div>
      <Field label="Notes" htmlFor="w-notes" error={errors.notes?.message}>
        <Textarea rows={3} {...register('notes')} {...fieldA11y('w-notes', errors.notes?.message)} />
      </Field>
      <ModalActions>
        <Button type="button" variant="outline" onClick={onDone} disabled={create.isPending}>
          Cancel
        </Button>
        <Button type="submit" loading={create.isPending}>
          Log workout
        </Button>
      </ModalActions>
    </form>
  )
}

export function LogWorkoutModal({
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
    <Modal open={open} onOpenChange={onOpenChange} title="Log a workout" description="Charts, KPIs and goals update right away." size="lg">
      <WorkoutForm sports={sports} defaultSportId={defaultSportId} onDone={() => onOpenChange(false)} />
    </Modal>
  )
}