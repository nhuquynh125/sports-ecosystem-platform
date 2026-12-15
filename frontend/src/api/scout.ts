import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/api/client'
import type { Page } from '@/api/types'

// ── types (mirror ScoutController / ScoutSupport / SportScoutService) ────────
export interface ScoutUser {
  id: number
  username: string
  full_name: string
  avatar_url: string | null
}
export interface AthleteProfile {
  id: number
  user_id: number
  user: ScoutUser | null
  age: number
  gender: string | null
  height_cm: number | null
  weight_kg: number | null
  sprint_100m_sec: number | null
  run_5km_min: number | null
  vertical_jump_cm: number | null
  agility_sec: number | null
  endurance_level: number | null
}
export interface BenchmarkSport {
  id: number
  name: string
  slug: string
}
export interface MetricRow {
  metric: string
  label: string
  value: number
  unit: string
  percentile: number
}
export interface MetricDetail {
  label: string
  unit: string
  value: number
  percentile: number
  z_score: number
  lower_is_better: boolean
}
export interface Recommendation {
  sport_id: number
  name: string
  slug: string
  confidence: number
  neighbors: number
}
export interface ReportSummary {
  id: number
  overall_score: number
  benchmark_sport: BenchmarkSport | null
  strengths: MetricRow[]
  weaknesses: MetricRow[]
  recommended_sports: Recommendation[]
  created_at: string | null
}
export interface PercentileBreakdown {
  benchmark_sport: BenchmarkSport
  metrics_evaluated: number
  percentiles: Record<string, number>
  metrics: Record<string, MetricDetail>
  sport_scores: { sport_id: number; name: string; slug: string; overall_score: number }[]
}
export interface ScoutReport extends ReportSummary {
  athlete_profile_id: number
  percentile_breakdown: PercentileBreakdown
  athlete: AthleteProfile | null
}
export interface ScoutAthlete extends AthleteProfile {
  latest_report: ReportSummary | null
}

export interface CompareMetric {
  metric: string
  label: string
  unit: string
  lower_is_better: boolean
  a: { value: number | null; percentile: number | null }
  b: { value: number | null; percentile: number | null }
  winner: 'a' | 'b' | 'tie' | null
}
export interface CompareSide extends AthleteProfile {
  overall_score: number
  strengths: MetricRow[]
  weaknesses: MetricRow[]
  recommended_sports: Recommendation[]
}
export interface Comparison {
  benchmark_sport: BenchmarkSport
  overall: { a: number; b: number; winner: 'a' | 'b' | 'tie' }
  metrics: CompareMetric[]
  athletes: { a: CompareSide; b: CompareSide }
}

export interface WatchlistEntry {
  id: number
  notes: string | null
  created_at: string | null
  athlete: ScoutAthlete
}

export interface EvaluatePayload {
  user_id?: number
  sport_id?: number
  athlete_profile_id?: number
  age?: number
  gender?: string | null
  height_cm?: number | null
  weight_kg?: number | null
  sprint_100m_sec?: number | null
  run_5km_min?: number | null
  vertical_jump_cm?: number | null
  agility_sec?: number | null
  endurance_level?: number | null
}

export interface AthleteListParams {
  q?: string
  min_score?: number
  sport_id?: number
  min_age?: number
  max_age?: number
  sort?: 'score' | 'age' | 'newest'
  direction?: 'asc' | 'desc'
  page?: number
  page_size?: number
}

export const scoutKeys = {
  report: (athleteProfileId: number) => ['scout', 'report', athleteProfileId] as const,
  athletes: (params: AthleteListParams) => ['scout', 'athletes', params] as const,
  watchlist: ['scout', 'watchlist'] as const,
  compare: (a: number, b: number, sportId: number | null) => ['scout', 'compare', a, b, sportId] as const,
  sports: ['scout', 'sports'] as const,
}

// ── evaluation / report ──────────────────────────────────────────────────────
export function useEvaluate() {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: (payload: EvaluatePayload) => api.post<ScoutReport>('/scout/evaluate', payload).then((r) => r.data),
    meta: { silent: true }, // the form shows the error inline
    onSuccess: (report) => {
      queryClient.setQueryData(scoutKeys.report(report.athlete_profile_id), report)
      void queryClient.invalidateQueries({ queryKey: ['scout', 'athletes'] })
    },
  })
}

/**
 * Served from the cache seeded by `useEvaluate`. On a cold load there is no "get report" endpoint,
 * so it re-evaluates the profile (which stores a new immutable snapshot).
 */
export function useReport(athleteProfileId: number | null) {
  return useQuery({
    queryKey: scoutKeys.report(athleteProfileId ?? 0),
    enabled: athleteProfileId !== null,
    staleTime: Infinity,
    gcTime: Infinity,
    retry: false,
    refetchOnWindowFocus: false,
    queryFn: () =>
      api
        .post<ScoutReport>('/scout/evaluate', { athlete_profile_id: athleteProfileId })
        .then((r) => r.data),
  })
}

// ── talent pool ──────────────────────────────────────────────────────────────
export function useAthletes(params: AthleteListParams) {
  return useQuery({
    queryKey: scoutKeys.athletes(params),
    placeholderData: keepPreviousData,
    queryFn: () => api.get<Page<ScoutAthlete>>('/scout/athletes', { params }).then((r) => r.data),
  })
}

export function useCompare(a: number | null, b: number | null, sportId: number | null) {
  const ready = a !== null && b !== null && a !== b
  return useQuery({
    queryKey: scoutKeys.compare(a ?? 0, b ?? 0, sportId),
    enabled: ready,
    retry: false,
    queryFn: () =>
      api
        .get<Comparison>('/scout/compare', {
          params: { athlete_a: a, athlete_b: b, sport_id: sportId ?? undefined },
        })
        .then((r) => r.data),
  })
}

// ── watchlist ────────────────────────────────────────────────────────────────
/** Up to 100 entries (API page_size cap): enough to know which table rows are starred. */
export function useWatchlist() {
  return useQuery({
    queryKey: scoutKeys.watchlist,
    queryFn: () =>
      api.get<Page<WatchlistEntry>>('/scout/watchlist', { params: { page_size: 100 } }).then((r) => r.data),
  })
}

export function useAddToWatchlist() {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: ({ athleteId, notes }: { athleteId: number; notes?: string | null }) =>
      api
        .post<WatchlistEntry>('/scout/watchlist', { athlete_profile_id: athleteId, notes: notes ?? null })
        .then((r) => r.data),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: scoutKeys.watchlist }),
  })
}

export function useRemoveFromWatchlist() {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: (athleteId: number) => api.delete<void>(`/scout/watchlist/${athleteId}`).then(() => undefined),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: scoutKeys.watchlist }),
  })
}

/** There is no PATCH endpoint: replace the entry (DELETE, then POST with the new notes). */
export function useSaveWatchlistNotes() {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: async ({ athleteId, notes }: { athleteId: number; notes: string | null }) => {
      await api.delete(`/scout/watchlist/${athleteId}`)
      return api.post<WatchlistEntry>('/scout/watchlist', { athlete_profile_id: athleteId, notes }).then((r) => r.data)
    },
    onSettled: () => queryClient.invalidateQueries({ queryKey: scoutKeys.watchlist }),
  })
}

// ── sports (tolerates both `[...]` and `{ items: [...] }` payloads) ──────────
export function useSportOptions() {
  return useQuery({
    queryKey: scoutKeys.sports,
    staleTime: 5 * 60_000,
    queryFn: () =>
      api.get<unknown>('/sports').then((r) => {
        const data = r.data
        const list = Array.isArray(data) ? data : ((data as { items?: unknown[] } | null)?.items ?? [])
        return (list as { id: number; name: string }[]).map((s) => ({ id: s.id, name: s.name }))
      }),
  })
}