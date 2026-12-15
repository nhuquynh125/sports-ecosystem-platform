import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/api/client'
import type { Page } from '@/api/types'

export const WORKOUT_TYPES = ['easy', 'long', 'interval', 'strength', 'match'] as const
export type WorkoutType = (typeof WORKOUT_TYPES)[number]

export const GOAL_METRICS = ['distance_km', 'target_pace', 'weekly_sessions', 'target_time_min'] as const
export type GoalMetric = (typeof GOAL_METRICS)[number]
export type GoalStatus = 'active' | 'completed' | 'expired'

export const GOAL_METRIC_META: Record<GoalMetric, { label: string; unit: string; hint: string }> = {
  distance_km: { label: 'Total distance', unit: 'km', hint: 'Sum of km from goal creation to the deadline' },
  target_pace: { label: 'Best pace', unit: 'min/km', hint: 'Reached when a run is at or below this pace' },
  weekly_sessions: { label: 'Weekly sessions', unit: 'sessions', hint: 'Sessions in the last 7 days' },
  target_time_min: { label: 'Total training time', unit: 'min', hint: 'Sum of minutes from goal creation to the deadline' },
}

interface SportRef {
  id: number
  name: string
  slug: string
}

export interface Workout {
  id: number
  user_id: number
  sport_id: number
  sport?: SportRef
  workout_date: string
  workout_type: WorkoutType
  duration_minutes: number
  distance_km: number | null
  pace_min_per_km: number | null
  calories: number | null
  avg_heart_rate: number | null
  notes: string | null
}

export interface Goal {
  id: number
  sport_id: number
  sport?: SportRef
  title: string
  target_metric: GoalMetric
  current_value: number
  target_value: number
  progress_pct: number
  deadline: string
  status: GoalStatus
}

export interface PaceTrendPoint {
  workout_id: number
  date: string
  workout_type: WorkoutType
  distance_km: number
  duration_minutes: number
  pace_min_per_km: number | null
}

export interface WeeklyVolume {
  week_start: string
  week_end: string
  distance_km: number
  duration_minutes: number
  sessions: number
}

export interface RestWindow {
  window_days: number
  training_days: number
  rest_days: number
}

export interface SportIQSummary {
  sport_id: number | null
  metrics: { avg_pace_min_per_km: number | null; weekly_distance_km: number; elo_rating: number }
  pace_trend: PaceTrendPoint[]
  weekly_volume: WeeklyVolume[]
  rest_days: { last_14_days: RestWindow; last_30_days: RestWindow }
}

export interface WorkoutFilters {
  sport_id?: number
  workout_type?: WorkoutType
  page: number
  page_size: number
}

export interface GoalFilters {
  sport_id?: number
  status?: GoalStatus
  page_size?: number
}

export interface WorkoutPayload {
  sport_id: number
  workout_date: string
  workout_type: WorkoutType
  duration_minutes: number
  distance_km: number | null
  notes: string | null
}

export interface GoalPayload {
  sport_id: number
  title: string
  target_metric: GoalMetric
  target_value: number
  deadline: string
}

export type SessionType = 'easy' | 'long' | 'interval' | 'rest'

export interface TrainingPlanDetail {
  id: number
  training_plan_id: number
  week_number: number
  day_of_week: number
  session_type: SessionType
  target_distance_km: number | null
  target_duration_min: number
  target_pace: number | null
  instructions: string | null
  is_completed: boolean
  completed_at: string | null
  workout_id: number | null
}

export interface TrainingPlan {
  id: number
  user_id: number
  sport_id: number
  goal_id: number | null
  sport?: SportRef
  goal?: Goal | null
  goal_description: string
  start_date: string
  end_date: string
  total_weeks: number
  ai_explanation: string
  status: 'active' | 'completed' | 'paused' | 'archived'
  completed_sessions: number
  total_sessions: number
  progress_pct: number
  details?: TrainingPlanDetail[]
  created_at?: string
}

export interface GenerateTrainingPlanPayload {
  sport_id?: number
  goal_description?: string
  total_weeks?: number
  start_date?: string
  current_distance_km?: number
  target_distance_km?: number
  current_time_min?: number
  target_time_min?: number
  goal_id?: number
}

export interface TogglePlanDetailResponse {
  detail: TrainingPlanDetail
  plan: TrainingPlan
  updated_goals: Goal[]
}

// ── helpers ──────────────────────────────────────────────────────────────────
/** min/km (e.g. 5.7) -> "5:42" */
export function formatPace(minPerKm: number | null | undefined): string {
  if (minPerKm == null || !Number.isFinite(minPerKm) || minPerKm <= 0) return '—'
  const total = Math.round(minPerKm * 60)
  return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, '0')}`
}

export function formatMinutes(minutes: number): string {
  if (minutes < 60) return `${minutes} min`
  return `${Math.floor(minutes / 60)}h ${String(minutes % 60).padStart(2, '0')}m`
}

/** Local YYYY-MM-DD, `offsetDays` from today. */
export function localDate(offsetDays = 0): string {
  const d = new Date()
  d.setDate(d.getDate() + offsetDays)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

// ── query keys: every SportIQ query lives under ['sportiq'] so one invalidation refreshes all ──
export const sportiqKeys = {
  all: ['sportiq'] as const,
  summary: (sportId?: number) => ['sportiq', 'summary', sportId ?? null] as const,
  workouts: (f: WorkoutFilters) => ['sportiq', 'workouts', f] as const,
  goals: (f: GoalFilters) => ['sportiq', 'goals', f] as const,
  trainingPlans: (sportId?: number) => ['sportiq', 'training-plans', sportId ?? null] as const,
}

// ── queries ──────────────────────────────────────────────────────────────────
export function useSportIQSummary(sportId?: number) {
  return useQuery({
    queryKey: sportiqKeys.summary(sportId),
    queryFn: () =>
      api.get<SportIQSummary>('/sportiq/summary', { params: { sport_id: sportId } }).then((r) => r.data),
    placeholderData: keepPreviousData,
  })
}

export function useWorkouts(filters: WorkoutFilters) {
  return useQuery({
    queryKey: sportiqKeys.workouts(filters),
    queryFn: () => api.get<Page<Workout>>('/sportiq/workouts', { params: filters }).then((r) => r.data),
    placeholderData: keepPreviousData,
  })
}

export function useGoals(filters: GoalFilters) {
  return useQuery({
    queryKey: sportiqKeys.goals(filters),
    queryFn: () => api.get<Page<Goal>>('/sportiq/goals', { params: filters }).then((r) => r.data),
    placeholderData: keepPreviousData,
  })
}

// ── mutations: invalidating ['sportiq'] refreshes KPIs, charts, history and goals at once ──
export function useCreateWorkout() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (payload: WorkoutPayload) => api.post('/sportiq/workouts', payload).then((r) => r.data),
    meta: { silent: true },
    onSuccess: () => qc.invalidateQueries({ queryKey: sportiqKeys.all }),
  })
}

export function useDeleteWorkout() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (id: number) => api.delete(`/sportiq/workouts/${id}`).then(() => undefined),
    onSuccess: () => qc.invalidateQueries({ queryKey: sportiqKeys.all }),
  })
}

export function useCreateGoal() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (payload: GoalPayload) => api.post<Goal>('/sportiq/goals', payload).then((r) => r.data),
    meta: { silent: true },
    onSuccess: () => qc.invalidateQueries({ queryKey: sportiqKeys.all }),
  })
}

export function useTrainingPlans(sportId?: number) {
  return useQuery({
    queryKey: sportiqKeys.trainingPlans(sportId),
    queryFn: () =>
      api.get<Page<TrainingPlan>>('/sportiq/training-plans', { params: { sport_id: sportId, page_size: 20 } }).then((r) => r.data),
  })
}

export function useGenerateTrainingPlan() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (payload: GenerateTrainingPlanPayload) =>
      api.post<TrainingPlan>('/sportiq/training-plans/generate', payload).then((r) => r.data),
    onSuccess: () => qc.invalidateQueries({ queryKey: sportiqKeys.all }),
  })
}

export function useTogglePlanDetail() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (detailId: number) =>
      api.patch<TogglePlanDetailResponse>(`/sportiq/training-plan-details/${detailId}/toggle`).then((r) => r.data),
    onSuccess: () => qc.invalidateQueries({ queryKey: sportiqKeys.all }),
  })
}