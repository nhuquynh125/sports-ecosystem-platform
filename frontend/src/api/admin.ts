import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '@/api/client'
import type { AdminUserListParams, Page, User } from '@/api/types'
import type { Role } from '@/config/roles'

export const adminKeys = {
  all: ['admin-users'] as const,
  list: (params: AdminUserListParams) => ['admin-users', 'list', params] as const,
  analytics: ['admin-analytics'] as const,
}

export interface AdminAnalyticsSummary {
  total_users: number
  active_users: number
  total_bookings: number
  confirmed_bookings: number
  total_booking_revenue: number
  matches_created: number
  completed_matches: number
  active_tournaments: number
  total_tournaments: number
  total_teams: number
  total_workouts: number
  total_training_plans: number
  total_scouting_reports: number
  total_clubs: number
}

export interface RoleCountItem {
  role: string
  label: string
  count: number
}

export interface WeeklyBookingPoint {
  week_start: string
  label: string
  count: number
  confirmed: number
  revenue: number
}

export interface WeeklyMatchPoint {
  week_start: string
  label: string
  count: number
}

export interface StatusCountItem {
  status: string
  count: number
}

export interface ModuleAdoptionItem {
  key: string
  module: string
  description: string
  active_users: number
  records: number
}

export interface AdminAnalyticsResponse {
  summary: AdminAnalyticsSummary
  users_by_role: RoleCountItem[]
  bookings_per_week: WeeklyBookingPoint[]
  matches_per_week: WeeklyMatchPoint[]
  matches_by_status: StatusCountItem[]
  tournaments_by_status: StatusCountItem[]
  module_adoption: ModuleAdoptionItem[]
}

export function useAdminAnalytics() {
  return useQuery({
    queryKey: adminKeys.analytics,
    queryFn: () => api.get<AdminAnalyticsResponse>('/admin/analytics').then((r) => r.data),
  })
}

export function useAdminUsers(params: AdminUserListParams) {
  return useQuery({
    queryKey: adminKeys.list(params),
    queryFn: () =>
      api
        .get<Page<User>>('/admin/users', {
          // Omit empty filters instead of sending `q=` / `role=`.
          params: {
            page: params.page,
            page_size: params.page_size,
            q: params.q || undefined,
            role: params.role || undefined,
            is_active: params.is_active,
          },
        })
        .then((r) => r.data),
    placeholderData: keepPreviousData,
  })
}

export function useSetUserStatus() {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: ({ userId, isActive }: { userId: number; isActive: boolean }) =>
      api.patch<User>(`/admin/users/${userId}/status`, { is_active: isActive }).then((r) => r.data),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: adminKeys.all }),
  })
}

export function useSetUserRoles() {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: ({ userId, roles }: { userId: number; roles: Role[] }) =>
      api.put<User>(`/admin/users/${userId}/roles`, { roles }).then((r) => r.data),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: adminKeys.all }),
  })
}
