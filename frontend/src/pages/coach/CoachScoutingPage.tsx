import { Pencil, Radar, Star } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router-dom'
import { getErrorMessage } from '@/api/client'
import {
  useAddToWatchlist,
  useAthletes,
  useRemoveFromWatchlist,
  useSaveWatchlistNotes,
  useSportOptions,
  useWatchlist,
  type ScoutAthlete,
} from '@/api/scout'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { Modal, ModalActions } from '@/components/shared/Modal'
import { PageHeader } from '@/components/shared/PageHeader'
import { UserAvatar } from '@/components/shared/UserAvatar'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select } from '@/components/ui/select'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { Textarea } from '@/components/ui/textarea'
import { useDebouncedValue } from '@/hooks/use-debounced-value'
import { athleteName, scoreVariant } from '@/lib/scout'
import { toast } from '@/lib/toast'
import { cn } from '@/lib/utils'

function parseNumber(value: string, min: number, max: number, integer = false): number | undefined {
  if (value.trim() === '' || !Number.isFinite(Number(value))) return undefined
  const n = Math.min(max, Math.max(min, Number(value)))
  return integer ? Math.floor(n) : n
}

function NotesForm({
  athlete,
  existingNotes,
  isOnList,
  onDone,
}: {
  athlete: ScoutAthlete
  existingNotes: string | null
  isOnList: boolean
  onDone: () => void
}) {
  const [notes, setNotes] = useState(existingNotes ?? '')
  const add = useAddToWatchlist()
  const save = useSaveWatchlistNotes()
  const remove = useRemoveFromWatchlist()
  const busy = add.isPending || save.isPending || remove.isPending
  const value = notes.trim() === '' ? null : notes.trim()

  function submit() {
    const done = () => {
      toast.success(isOnList ? 'Notes updated' : 'Added to watchlist')
      onDone()
    }
    if (isOnList) save.mutate({ athleteId: athlete.id, notes: value }, { onSuccess: done })
    else add.mutate({ athleteId: athlete.id, notes: value }, { onSuccess: done })
  }

  return (
    <div>
      <label htmlFor="watch-notes" className="mb-1.5 block text-sm font-medium">Coach notes</label>
      <Textarea id="watch-notes" rows={5} maxLength={2000} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder="Strengths, concerns, follow-ups…" />
      <ModalActions>
        {isOnList && (
          <Button
            type="button"
            variant="ghost"
            className="text-destructive hover:text-destructive sm:mr-auto"
            disabled={busy}
            onClick={() => remove.mutate(athlete.id, { onSuccess: () => { toast.info('Removed from watchlist'); onDone() } })}
          >
            Remove from watchlist
          </Button>
        )}
        <Button type="button" variant="outline" onClick={onDone} disabled={busy}>Cancel</Button>
        <Button type="button" onClick={submit} loading={add.isPending || save.isPending}>
          {isOnList ? 'Save notes' : 'Add to watchlist'}
        </Button>
      </ModalActions>
    </div>
  )
}

export function CoachScoutingPage() {
  const [page, setPage] = useState(1)
  const [pageSize, setPageSize] = useState(20)
  const [q, setQ] = useState('')
  const [sport, setSport] = useState('')
  const [minScore, setMinScore] = useState('')
  const [minAge, setMinAge] = useState('')
  const [maxAge, setMaxAge] = useState('')
  const [editing, setEditing] = useState<ScoutAthlete | null>(null)

  const dMinScore = useDebouncedValue(minScore)
  const dMinAge = useDebouncedValue(minAge)
  const dMaxAge = useDebouncedValue(maxAge)

  const sports = useSportOptions()
  const athletes = useAthletes({
    q: q || undefined,
    sport_id: sport ? Number(sport) : undefined,
    min_score: parseNumber(dMinScore, 0, 100),
    min_age: parseNumber(dMinAge, 0, 120, true),
    max_age: parseNumber(dMaxAge, 0, 120, true),
    sort: 'score',
    direction: 'desc',
    page,
    page_size: pageSize,
  })
  const watchlist = useWatchlist()
  const add = useAddToWatchlist()
  const remove = useRemoveFromWatchlist()

  const entries = new Map((watchlist.data?.items ?? []).map((entry) => [entry.athlete.id, entry]))
  const toggling = add.isPending || remove.isPending

  function toggle(athlete: ScoutAthlete) {
    if (entries.has(athlete.id)) {
      remove.mutate(athlete.id, { onSuccess: () => toast.info('Removed from watchlist', athleteName(athlete)) })
    } else {
      add.mutate({ athleteId: athlete.id }, { onSuccess: () => toast.success('Added to watchlist', athleteName(athlete)) })
    }
  }

  function makeColumns(withNotes: boolean): DataTableColumn<ScoutAthlete>[] {
    const columns: DataTableColumn<ScoutAthlete>[] = [
      {
        id: 'athlete',
        header: 'Athlete',
        cell: (p) => (
          <div className="flex items-center gap-3">
            <UserAvatar name={athleteName(p)} src={p.user?.avatar_url} />
            <div className="min-w-0">
              <p className="truncate font-medium">{athleteName(p)}</p>
              {p.user && <p className="truncate text-xs text-muted-foreground">@{p.user.username}</p>}
            </div>
          </div>
        ),
      },
      { id: 'age', header: 'Age', cell: (p) => <span className="tabular-nums">{p.age}</span> },
      {
        id: 'score',
        header: 'Overall',
        cell: (p) =>
          p.latest_report ? (
            <Badge variant={scoreVariant(p.latest_report.overall_score)} className="tabular-nums">
              {p.latest_report.overall_score.toFixed(1)}
            </Badge>
          ) : (
            <span className="text-xs text-muted-foreground">Not evaluated</span>
          ),
      },
      {
        id: 'sports',
        header: 'Recommended sports',
        cell: (p) => (
          <div className="flex flex-wrap gap-1">
            {(p.latest_report?.recommended_sports ?? []).slice(0, 3).map((rec) => (
              <Badge key={rec.sport_id} variant="outline" title={`${Math.round(rec.confidence)}% confidence`}>
                {rec.name}
              </Badge>
            ))}
          </div>
        ),
      },
    ]
    if (withNotes) {
      columns.push({
        id: 'notes',
        header: 'Notes',
        cell: (p) => <span className="line-clamp-2 max-w-[260px] text-sm text-muted-foreground">{entries.get(p.id)?.notes ?? '—'}</span>,
      })
    }
    columns.push({
      id: 'actions',
      header: <span className="sr-only">Actions</span>,
      className: 'text-right',
      cell: (p) => {
        const listed = entries.has(p.id)
        return (
          <div className="flex justify-end gap-1">
            <Button asChild variant="outline" size="sm">
              <Link to={`/scout/report/${p.id}`}>Report</Link>
            </Button>
            <Button
              variant="ghost"
              size="icon"
              aria-pressed={listed}
              aria-label={`${listed ? 'Remove' : 'Add'} ${athleteName(p)} ${listed ? 'from' : 'to'} watchlist`}
              title={listed ? 'Remove from watchlist' : 'Add to watchlist'}
              disabled={toggling}
              onClick={() => toggle(p)}
            >
              <Star className={cn(listed && 'fill-warning text-warning')} aria-hidden />
            </Button>
            <Button variant="ghost" size="icon" aria-label={`Notes for ${athleteName(p)}`} title="Coach notes" onClick={() => setEditing(p)}>
              <Pencil aria-hidden />
            </Button>
          </div>
        )
      },
    })
    return columns
  }

  const resetPage = () => setPage(1)

  return (
    <>
      <PageHeader
        title="Talent discovery"
        description="Athletes who allow scouting, ranked by their latest AI score."
        actions={<Button asChild><Link to="/scout/evaluate"><Radar aria-hidden />Evaluate athlete</Link></Button>}
      />

      <Tabs defaultValue="pool">
        <TabsList>
          <TabsTrigger value="pool">Talent pool</TabsTrigger>
          <TabsTrigger value="watchlist">My watchlist ({watchlist.data?.total ?? 0})</TabsTrigger>
        </TabsList>

        <TabsContent value="pool">
          <DataTable
            caption="Scoutable athletes"
            columns={makeColumns(false)}
            data={athletes.data?.items ?? []}
            getRowId={(p) => p.id}
            isLoading={athletes.isPending}
            isFetching={athletes.isFetching}
            error={athletes.isError && !athletes.data ? getErrorMessage(athletes.error) : null}
            onRetry={() => void athletes.refetch()}
            search={{ value: q, placeholder: 'Search by name or username', onChange: (v) => { setQ(v); resetPage() } }}
            filters={
              <>
                <Select value={sport} onChange={(e) => { setSport(e.target.value); resetPage() }} aria-label="Filter by recommended sport" className="w-[170px]">
                  <option value="">Any sport</option>
                  {(sports.data ?? []).map((s) => (
                    <option key={s.id} value={s.id}>{s.name}</option>
                  ))}
                </Select>
                <Input type="number" min={0} max={100} inputMode="numeric" value={minScore} onChange={(e) => { setMinScore(e.target.value); resetPage() }} placeholder="Min score" aria-label="Minimum overall score" className="w-[110px]" />
                <Input type="number" min={0} inputMode="numeric" value={minAge} onChange={(e) => { setMinAge(e.target.value); resetPage() }} placeholder="Min age" aria-label="Minimum age" className="w-[100px]" />
                <Input type="number" min={0} inputMode="numeric" value={maxAge} onChange={(e) => { setMaxAge(e.target.value); resetPage() }} placeholder="Max age" aria-label="Maximum age" className="w-[100px]" />
              </>
            }
            pagination={{
              page,
              pageSize,
              total: athletes.data?.total ?? 0,
              onPageChange: setPage,
              onPageSizeChange: (size) => { setPageSize(size); setPage(1) },
            }}
            emptyTitle="No athletes match"
            emptyDescription="Relax the filters, or ask athletes to enable scouting in their account."
          />
        </TabsContent>

        <TabsContent value="watchlist">
          <DataTable
            caption="Watchlist"
            columns={makeColumns(true)}
            data={(watchlist.data?.items ?? []).map((entry) => entry.athlete)}
            getRowId={(p) => p.id}
            isLoading={watchlist.isPending}
            isFetching={watchlist.isFetching}
            error={watchlist.isError && !watchlist.data ? getErrorMessage(watchlist.error) : null}
            onRetry={() => void watchlist.refetch()}
            emptyTitle="Your watchlist is empty"
            emptyDescription="Star an athlete in the talent pool to follow them here."
          />
        </TabsContent>
      </Tabs>

      <Modal
        open={editing !== null}
        onOpenChange={(open) => !open && setEditing(null)}
        title={editing ? `Notes · ${athleteName(editing)}` : 'Notes'}
        description="Private to you. Saving adds the athlete to your watchlist."
      >
        {editing && (
          <NotesForm
            key={editing.id}
            athlete={editing}
            existingNotes={entries.get(editing.id)?.notes ?? null}
            isOnList={entries.has(editing.id)}
            onDone={() => setEditing(null)}
          />
        )}
      </Modal>
    </>
  )
}