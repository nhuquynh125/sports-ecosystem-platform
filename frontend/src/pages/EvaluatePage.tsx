import { zodResolver } from '@hookform/resolvers/zod'
import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { useNavigate } from 'react-router-dom'
import { z } from 'zod'
import { useEvaluate, useSportOptions, type EvaluatePayload } from '@/api/scout'
import { Field } from '@/components/Field'
import { FormAlert } from '@/components/FormAlert'
import { PageHeader } from '@/components/PageHeader'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { fieldA11y } from '@/lib/field'
import { applyApiErrors } from '@/lib/forms'
import { toast } from '@/lib/toast'

const optional = (min: number, max: number, label: string, integer = false) =>
  z
    .string()
    .trim()
    .refine(
      (v) => v === '' || ((integer ? /^\d+$/ : /^\d+(\.\d+)?$/).test(v) && Number(v) >= min && Number(v) <= max),
      `${label} must be ${min}â€“${max}`,
    )

const schema = z.object({
  user_id: z.string().trim().refine((v) => v === '' || /^\d+$/.test(v), 'Must be a numeric user id'),
  age: z.string().trim().refine((v) => /^\d+$/.test(v) && Number(v) >= 8 && Number(v) <= 80, 'Age must be 8â€“80'),
  gender: z.enum(['', 'male', 'female', 'other']),
  sport_id: z.string(),
  height_cm: optional(100, 250, 'Height'),
  weight_kg: optional(25, 250, 'Weight'),
  sprint_100m_sec: optional(9, 30, '100 m sprint'),
  run_5km_min: optional(12, 90, '5 km run'),
  vertical_jump_cm: optional(5, 150, 'Vertical jump'),
  agility_sec: optional(5, 30, 'Agility shuttle'),
  endurance_level: optional(1, 10, 'Endurance', true),
})
type FormValues = z.infer<typeof schema>

const PERFORMANCE = ['sprint_100m_sec', 'run_5km_min', 'vertical_jump_cm', 'agility_sec', 'endurance_level'] as const
const SERVER_FIELDS = ['age', 'gender', 'height_cm', 'weight_kg', ...PERFORMANCE] as const

const BODY_FIELDS = [
  { name: 'height_cm', label: 'Height (cm)', hint: '100â€“250' },
  { name: 'weight_kg', label: 'Weight (kg)', hint: '25â€“250' },
] as const
const PERFORMANCE_FIELDS = [
  { name: 'sprint_100m_sec', label: '100 m sprint (s)', hint: 'Lower is better Â· 9â€“30' },
  { name: 'run_5km_min', label: '5 km run (min)', hint: 'Lower is better Â· 12â€“90' },
  { name: 'vertical_jump_cm', label: 'Vertical jump (cm)', hint: '5â€“150' },
  { name: 'agility_sec', label: 'Agility shuttle (s)', hint: 'Lower is better Â· 5â€“30' },
  { name: 'endurance_level', label: 'Endurance (1â€“10)', hint: 'Self-rated or test-based Â· whole number' },
] as const

export function EvaluatePage() {
  const navigate = useNavigate()
  const sports = useSportOptions()
  const evaluate = useEvaluate()
  const [formError, setFormError] = useState<string | null>(null)

  const {
    register,
    handleSubmit,
    setError,
    formState: { errors },
  } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: {
      user_id: '', age: '', gender: '', sport_id: '', height_cm: '', weight_kg: '',
      sprint_100m_sec: '', run_5km_min: '', vertical_jump_cm: '', agility_sec: '', endurance_level: '',
    },
  })

  function onSubmit(values: FormValues) {
    setFormError(null)
    if (PERFORMANCE.filter((key) => values[key].trim() !== '').length < 3) {
      setFormError('Provide at least 3 of: sprint, 5 km run, vertical jump, agility and endurance.')
      return
    }
    const num = (v: string) => (v.trim() === '' ? null : Number(v))
    const payload: EvaluatePayload = {
      age: Number(values.age),
      gender: values.gender || null,
      height_cm: num(values.height_cm),
      weight_kg: num(values.weight_kg),
      sprint_100m_sec: num(values.sprint_100m_sec),
      run_5km_min: num(values.run_5km_min),
      vertical_jump_cm: num(values.vertical_jump_cm),
      agility_sec: num(values.agility_sec),
      endurance_level: num(values.endurance_level),
    }
    if (values.user_id) payload.user_id = Number(values.user_id)
    if (values.sport_id) payload.sport_id = Number(values.sport_id)

    evaluate.mutate(payload, {
      onSuccess: (report) => {
        toast.success('Scouting report ready')
        navigate(`/scout/report/${report.athlete_profile_id}`)
      },
      onError: (error) => setFormError(applyApiErrors(error, setError, SERVER_FIELDS)),
    })
  }

  return (
    <>
      <PageHeader
        title="Evaluate athlete"
        description="Enter physical test results to get a percentile-based AI scouting report. Advisory only."
      />
      <form onSubmit={handleSubmit(onSubmit)} noValidate className="max-w-3xl space-y-6">
        <FormAlert message={formError} />

        <Card>
          <CardHeader>
            <CardTitle>Athlete</CardTitle>
            <CardDescription>Leave the user id empty to evaluate your own profile. Coaches can only evaluate athletes who allow scouting.</CardDescription>
          </CardHeader>
          <CardContent className="grid gap-4 sm:grid-cols-2">
            <Field label="Athlete user ID" htmlFor="ev-user" error={errors.user_id?.message} hint="Optional">
              <Input {...register('user_id')} {...fieldA11y('ev-user', errors.user_id?.message, 'x')} inputMode="numeric" />
            </Field>
            <Field label="Age" htmlFor="ev-age" error={errors.age?.message} required>
              <Input {...register('age')} {...fieldA11y('ev-age', errors.age?.message)} inputMode="numeric" />
            </Field>
            <Field label="Gender" htmlFor="ev-gender" error={errors.gender?.message}>
              <Select {...register('gender')} {...fieldA11y('ev-gender', errors.gender?.message)}>
                <option value="">Not specified</option>
                <option value="male">Male</option>
                <option value="female">Female</option>
                <option value="other">Other</option>
              </Select>
            </Field>
            <Field label="Benchmark sport" htmlFor="ev-sport" hint="Default: the best-fitting sport">
              <Select {...register('sport_id')} id="ev-sport">
                <option value="">Best fit (automatic)</option>
                {(sports.data ?? []).map((s) => (
                  <option key={s.id} value={s.id}>{s.name}</option>
                ))}
              </Select>
            </Field>
            {BODY_FIELDS.map(({ name, label, hint }) => (
              <Field key={name} label={label} htmlFor={`ev-${name}`} error={errors[name]?.message} hint={hint}>
                <Input {...register(name)} {...fieldA11y(`ev-${name}`, errors[name]?.message, 'x')} inputMode="decimal" />
              </Field>
            ))}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Performance tests</CardTitle>
            <CardDescription>At least 3 of the 5 are required for a reliable score.</CardDescription>
          </CardHeader>
          <CardContent className="grid gap-4 sm:grid-cols-2">
            {PERFORMANCE_FIELDS.map(({ name, label, hint }) => (
              <Field key={name} label={label} htmlFor={`ev-${name}`} error={errors[name]?.message} hint={hint}>
                <Input {...register(name)} {...fieldA11y(`ev-${name}`, errors[name]?.message, 'x')} inputMode="decimal" />
              </Field>
            ))}
          </CardContent>
        </Card>

        <div className="flex justify-end">
          <Button type="submit" size="lg" loading={evaluate.isPending}>
            Generate report
          </Button>
        </div>
      </form>
    </>
  )
}