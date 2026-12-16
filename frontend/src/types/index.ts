import type { AppLocale } from '@/i18n'

export interface User {
  id: number
  name: string
  email: string
  timezone: string | null
  /** The language the user reads the app in, saved on their account. Changes wording only. */
  locale: AppLocale
  /** Whether the AI coach is open to this account and, if not, why. Informational: the server enforces it. */
  ai_access: { allowed: boolean; reason: AiAccessReason }
  /** True only for an account with no age standing when the operator lets existing accounts confirm for themselves. */
  age_confirmation_available: boolean
  /** Notices whose current version this account has not accepted yet. */
  pending_documents: LegalDocumentKey[]
  onboarding: { status: OnboardingStatus; step: number }
  /** What this deployment allows right now, so a screen can say so instead of failing at the click. */
  features: { voiding: boolean; account_deletion: boolean }
}

export type AiAccessReason = 'allowed' | 'age_unconfirmed' | 'restricted' | 'profile_under_18' | 'notice_not_accepted'
export type OnboardingStatus = 'pending' | 'in_progress' | 'completed' | 'skipped'
export type LegalDocumentKey = 'terms' | 'privacy' | 'ai_notice'

export interface LegalDocumentInfo {
  document: LegalDocumentKey
  version: string
  draft: boolean
  required_at_registration: boolean
}

export interface LegalDocumentText {
  document: LegalDocumentKey
  version: string
  draft: boolean
  locale: AppLocale
  text: string
}

export interface ConsentSummary {
  current: { document: LegalDocumentKey; version: string; draft: boolean; accepted_at: string | null }[]
  history: { document: LegalDocumentKey; version: string; accepted_at: string }[]
  pending: LegalDocumentKey[]
}

/** The fixed choices the setup collects (the server accepts only these). */
export type LimitationCode =
  | 'none'
  | 'prefer_not_to_say'
  | 'back'
  | 'neck'
  | 'shoulder'
  | 'elbow_wrist'
  | 'hip'
  | 'knee'
  | 'ankle_foot'
  | 'heart_or_blood_pressure'
  | 'pregnancy_or_postpartum'
  | 'other'
export type ActivityCode = 'strength' | 'walking' | 'running' | 'cycling' | 'swimming' | 'sport' | 'mobility' | 'hiit'

/** How the AI coach sounds. A voice only: it never changes training rules or what the coach may do. */
export type CoachStyle = 'supportive' | 'balanced' | 'intense'

/** How much the AI coach writes. Length and depth only; safety cautions are never dropped. */
export type ResponseDetail = 'concise' | 'standard' | 'detailed'

export interface CoachingPreferences {
  coach_style: CoachStyle
  response_detail: ResponseDetail
}

export interface FitnessProfile {
  id: number
  height_cm: number | null
  weight_kg: number | null
  age: number | null
  sex: string | null
  fitness_level: string | null
  primary_goal: string | null
  secondary_goal: string | null
  equipment: string[]
  preferred_training_days: number[]
  preferred_training_duration_minutes: number | null
  /** null = not answered yet (setup requires an answer; "none" and "prefer not to say" are answers). */
  limitations?: LimitationCode[] | null
  preferred_activities?: ActivityCode[]
  coach_style: CoachStyle
  response_detail: ResponseDetail
  updated_at: string | null
}

export interface TrainingSchedule {
  id: number
  activity_type: string
  day_of_week: number
  start_time: string
  expected_duration_minutes: number
  intensity: string | null
  notes: string | null
}

export type ActivityType = 'steps' | 'treadmill' | 'strength' | 'sport' | 'recovery' | 'weight'

export interface ActivityLog {
  id: number
  type: ActivityType
  logged_date: string
  duration_minutes: number | null
  distance_km: number | null
  /** Derived by the server from distance and duration; never entered. */
  speed_kmh: number | null
  pace_seconds_per_km: number | null
  intensity: string | null
  notes: string | null
  metadata: Record<string, unknown> | null
  workout_session_id: number | null
  created_at: string | null
}

/**
 * How much to trust recorded numbers: `entered` was typed by the user,
 * `as_planned` is the plan's target assumed after a one-tap "done" (weak
 * evidence, not measured performance), `migrated` was converted from older logs.
 */
export type PerformanceRecordedAs = 'entered' | 'as_planned' | 'migrated'

export interface PerformedSet {
  set_number: number
  reps: number | null
  weight_kg: number | null
  duration_seconds: number | null
  completed: boolean
}

export interface PlannedTarget {
  sets: number | null
  reps: number | null
  weight_kg: number | null
  duration_seconds: number | null
}

/** What the user actually did for a planned exercise — kept apart from the plan's targets. */
export interface ExercisePerformance {
  recorded_as: PerformanceRecordedAs
  sets: PerformedSet[]
}

export interface WorkoutExercise {
  id: number
  exercise_name: string
  exercise_slug: string | null
  recorded_as: PerformanceRecordedAs
  planned: PlannedTarget | null
  performed_sets: PerformedSet[]
  sets: number | null
  reps: number | null
  weight_kg: number | null
  duration_seconds: number | null
  notes: string | null
}

export interface WorkoutSession {
  id: number
  logged_date: string
  duration_minutes: number | null
  notes: string | null
  exercises: WorkoutExercise[]
  voided_at?: string
}

export interface Conversation {
  id: number
  title: string | null
  updated_at: string | null
  created_at: string | null
}

export type MessageRole = 'user' | 'assistant' | 'system'

export interface ToolCallTrace {
  name: string
  arguments: Record<string, unknown>
  result: unknown
}

/** What a save or replacement actually did, read back from the database by the server after it persisted. */
export type SaveOutcome = 'added' | 'replaced' | 'rest'

export interface SavedDay {
  date: string
  outcome: SaveOutcome
  /** The workout's name as stored; null for a rest day. */
  title: string | null
}

export interface SaveResult {
  version: number
  days: SavedDay[]
}

/**
 * Whether a replacement question can be answered right now, decided by the server at the moment of reading (never by the
 * wording of a message): only a live, unexpired, unused question that the conversation is waiting on is `actionable`.
 */
export interface MessageConfirmation {
  kind: 'replacement'
  actionable: boolean
  expires_at: string | null
}

export interface Message {
  id: number
  role: MessageRole
  content: string
  meta: { tool_calls?: ToolCallTrace[]; save_result?: SaveResult } | null
  confirmation?: MessageConfirmation | null
  created_at: string | null
}

export interface ProgressSummary {
  current_weight_kg: number | null
  starting_weight_kg: number | null
  weight_change_kg: number | null
  workouts_this_week: number
  average_steps: number
}

export interface DashboardData {
  profile: FitnessProfile | null
  today_activity: ActivityLog[]
  upcoming_schedule: Array<{
    date: string
    activity_type: string
    start_time: string
    intensity: string | null
  }>
  progress: ProgressSummary
  coach_recommendation: string | null
  coach_recommendation_unavailable_reason:
    | 'not_configured'
    | 'rate_limited'
    | 'unavailable'
    | 'onboarding_pending'
    | 'account_age_unconfirmed'
    | 'account_restricted'
    | 'account_profile_under_18'
    | 'account_notice_not_accepted'
    | null
}

export interface ProgressData {
  summary: ProgressSummary
  weight_series: Array<{ date: string; weight_kg: number }>
  steps_series: Array<{ date: string; steps: number }>
  weekly_workouts: Array<{ week_start: string; workouts: number }>
}

export type PlanExerciseStatus = 'pending' | 'completed' | 'partial' | 'skipped'

export type WorkoutPlanStatus = 'planned' | 'in_progress' | 'completed' | 'partial' | 'skipped'

export type WorkoutPlanSource = 'ai' | 'manual' | 'schedule'

export type ExerciseImageStatus = 'pending' | 'generating' | 'ready' | 'failed'

export interface WorkoutPlanExercise {
  id: number
  exercise_name: string
  planned_sets: number | null
  planned_reps: number | null
  planned_weight_kg: number | null
  planned_duration_seconds: number | null
  position: number
  status: PlanExerciseStatus
  actual_sets: number | null
  actual_reps: number | null
  actual_weight_kg: number | null
  actual_duration_seconds: number | null
  completed_at: string | null
  notes: string | null
  /** What the user actually did (separate from the planned_* targets above); null until recorded. */
  performance: ExercisePerformance | null
  /** Global demonstration image; only set once it has been generated. */
  image_url: string | null
  image_status: ExerciseImageStatus | null
  /** Sets entered and then unticked: kept for the user, counted nowhere. */
  draft?: { sets: Array<{ reps: number | null; weight_kg: number | null; duration_seconds: number | null; completed: boolean }> } | null
  /** An upcoming weight that rests on records since removed. The weight itself is unchanged. */
  load_warning?: 'evidence_removed' | null
}

export interface WorkoutPlan {
  id: number
  planned_date: string
  activity_type: string
  title: string
  source: WorkoutPlanSource
  status: WorkoutPlanStatus
  duration_minutes: number | null
  reasoning: string | null
  reasoning_factors: string[]
  training_schedule_id: number | null
  notes: string | null
  exercises: WorkoutPlanExercise[]
  updated_at: string | null
}

export interface RecoveryCheckin {
  id: number
  checkin_date: string
  energy: number
  soreness: number
  motivation: number
  perceived_difficulty: number | null
  pain_notes: string | null
}

export interface AdherencePoint {
  week_start: string
  week_end: string
  adherence_pct: number | null
}

export interface AdherenceSummary {
  start_date: string
  end_date: string
  adherence_pct: number | null
  due_exercise_count: number
  planned_workouts_completed: number
  planned_workouts_partial: number
  planned_workouts_skipped: number
  active_days: number
}

export interface AdherenceData {
  series: AdherencePoint[]
  summary: AdherenceSummary
}

/**
 * What a day of the week is, from what is stored (see the server's WeekOverviewService):
 * `not_marked_done` is a past plan nobody marked done, which is NOT the same as missed;
 * `nothing` is a day with no plan and no logged workout, which is NOT the same as a rest day.
 */
export type WeekDayState =
  | 'completed'
  | 'partial'
  | 'in_progress'
  | 'planned'
  | 'not_marked_done'
  | 'skipped'
  | 'rest'
  | 'activity_only'
  | 'nothing'

/** A workout the user logged themselves; `session` carries its exercises when it was logged set by set. */
export interface WeekActivity extends ActivityLog {
  session?: WorkoutSession | null
}

/**
 * One daily step entry, as the user logged it. Steps are a measurement, not a workout: they never make a plan
 * completed, and entries are never added together (the data does not say whether two entries on one date are
 * separate walks or running totals). `steps` is null when the entry has no usable count.
 */
export interface WeekSteps {
  id: number
  logged_date: string
  steps: number | null
  created_at: string | null
}

export interface WeeklyPlanDay {
  date: string
  weekday: string
  is_today: boolean
  is_past: boolean
  state: WeekDayState
  plan: WorkoutPlan | null
  activities: WeekActivity[]
  steps: WeekSteps[]
}

export interface WeekInfo {
  start: string
  end: string
  /** The user's own "today", decided by the server from their stored timezone. */
  today: string
  timezone: string
}

export interface WeekOverview {
  week: WeekInfo
  days: WeeklyPlanDay[]
}

export interface WeeklyAdaptationResult {
  applied: boolean
  explanation: string | null
  decision_summary?: string
  reasoning_factors?: string[]
  changes?: string[]
  skipped?: Array<{ date: string; reason: string }>
  cleared?: string[]
  /** The application's own notes about anything it would not take from the model (e.g. a starting weight with nothing to base it on). */
  notices?: string[]
  error?: string
}

export interface WeeklySummary {
  week_start: string
  stats: AdherenceSummary
  coach_insight: string
  next_week_focus: string
  generated_at: string
}

export type ProgressionDecision = 'INCREASE' | 'MAINTAIN' | 'DECREASE' | 'INSUFFICIENT_DATA' | 'MANUAL_REVIEW'

export type ProgressionEvidenceQuality = 'strong' | 'limited' | 'insufficient' | 'none'

export interface ProgressionTarget {
  sets: number | null
  reps: number | null
  weight_kg: number | null
  duration_seconds: number | null
}

export interface ProgressionSession {
  date: string | null
  recorded_as: string
  performed: string
  target: string | null
  /** null when it cannot be said (no target, or a value was not recorded). */
  target_reached: boolean | null
  sets_reaching_target: number | null
  planned_sets: number | null
  top_load_kg: number | null
}

/** One calculated recommendation. The server owns every number in it; the client only shows it. */
export type ProgressionState = 'suggested' | 'kept' | 'needs_review' | 'insufficient_data' | 'no_change' | 'unavailable'

export interface ProgressionItem {
  exercise: { name: string; slug: string | null }
  decision: ProgressionDecision
  current_target: (ProgressionTarget & { source: string }) | null
  proposed_target: (ProgressionTarget & { change_percent: number; step_kg: number; from: number; to: number }) | null
  supporting_sessions: ProgressionSession[]
  evidence_quality: ProgressionEvidenceQuality
  reason_codes: string[]
  reasons: string[]
  safety_caveats: string[]
  policy_version: string
  as_of: string
  /** The upcoming session this applies to (the exercise's NEXT one only). */
  applies_to: { date: string; title: string | null; plan_status: string | null } | null
  /** Later sessions with this exercise: listed so it is clear they are NOT being changed. */
  later_sessions: Array<{ date: string; title: string }>
  /** One plain state per exercise, decided by the server so every screen says the same thing. */
  state: ProgressionState
  actionable: boolean
  not_actionable_reason: string | null
  /** Set when the user chose to keep the current target for exactly this recommendation. */
  dismissed: { at: string } | null
  /** Opaque, server-issued. Present only when the change can be approved. */
  proposal: { id: string; expires_at: string } | null
}

export interface ProgressionSessionSummary {
  date: string
  title: string | null
  plan_status: string | null
  exercises: number
  suggested: number
}

export interface ProgressionList {
  data: ProgressionItem[]
  sessions: ProgressionSessionSummary[]
  summary: Record<ProgressionState, number>
  meta: { policy_version: string; max_exercises: number; generated_at: string }
}

export interface ProgressionApplied {
  applied: true
  exercise: { name: string; slug: string }
  date: string
  from_kg: number
  to_kg: number
}
