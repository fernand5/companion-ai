import type { ActivityCode, LimitationCode } from '@/types'

/** The fixed lists the server accepts (App\Services\Fitness\ProfileChoices). Codes only: the words come from the catalog. */
export const LIMITATION_CODES: LimitationCode[] = [
  'back',
  'neck',
  'shoulder',
  'elbow_wrist',
  'hip',
  'knee',
  'ankle_foot',
  'heart_or_blood_pressure',
  'pregnancy_or_postpartum',
  'other',
]

/** Answers that stand alone: choosing one clears the specific areas, and choosing an area clears them. */
export const STANDALONE_LIMITATIONS: LimitationCode[] = ['none', 'prefer_not_to_say']

export const ACTIVITY_CODES: ActivityCode[] = ['strength', 'walking', 'running', 'cycling', 'swimming', 'sport', 'mobility', 'hiit']

export const FITNESS_LEVELS = ['beginner', 'intermediate', 'advanced'] as const

/** 0 = Sunday ... 6 = Saturday, as the server stores `preferred_training_days`. */
export const WEEK_DAYS = [1, 2, 3, 4, 5, 6, 0] as const
