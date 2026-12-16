/**
 * The settings a staff screen reads and changes (HW-E30-F02-T03, T04;
 * docs/12 §12.4, 09 §6).
 *
 * The API sends the allowlist, so this file holds no list of keys — only what
 * each one MEANS, which is the part a screen has to say out loud. §12.4 asks
 * the confirmation dialog to state the exact effect of the change, and an
 * effect written beside the control is an effect that goes stale beside it;
 * written here, every screen says the same sentence.
 */

import { staffRequest, type StaffResponse } from '@/lib/staff-auth';

/** One setting as the platform list sends it. */
export type PlatformSetting = {
  key: string;
  value: unknown;
  tenant_overridable: boolean;
};

/** One setting as a municipality's list sends it: default, override, in force. */
export type TenantSetting = {
  key: string;
  platform: unknown;
  /** Null when this municipality has not set one — inherited, not "off". */
  override: unknown;
  effective: unknown;
  tenant_overridable: boolean;
};

export function readSettings<T>(body: unknown): T[] {
  const payload = (body ?? {}) as { data?: unknown };

  return Array.isArray(payload.data) ? (payload.data as T[]) : [];
}

export function fetchPlatformSettings(): Promise<StaffResponse> {
  return staffRequest('GET', '/api/v1/staff/settings');
}

export function fetchTenantSettings(tenantKey: string): Promise<StaffResponse> {
  return staffRequest('GET', `/api/v1/staff/tenants/${tenantKey}/settings`);
}

export function changePlatformSetting(key: string, value: unknown, reason: string): Promise<StaffResponse> {
  return staffRequest('PUT', `/api/v1/staff/settings/${key}`, { value, reason, confirm: true });
}

export function changeTenantSetting(
  tenantKey: string,
  key: string,
  value: unknown,
  reason: string,
): Promise<StaffResponse> {
  return staffRequest('PUT', `/api/v1/staff/tenants/${tenantKey}/settings/${key}`, {
    value,
    reason,
    confirm: true,
  });
}

/* -------------------------------------------------------------------------
 | What each setting is, and what changing it does
 * ---------------------------------------------------------------------- */

export type Choice = { value: unknown; label: string; effect: string };

export type SettingShape =
  | { kind: 'choice'; label: string; help: string; choices: Choice[] }
  | { kind: 'hours'; label: string; help: string; min: number; max: number };

const SHAPES: Record<string, SettingShape> = {
  'issues.submissions_paused': {
    kind: 'choice',
    label: 'New reports',
    help: 'The kill switch. Pausing the platform pauses every municipality; pausing one leaves the others alone.',
    choices: [
      { value: false, label: 'Open', effect: 'New reports can be sent.' },
      {
        value: true,
        label: 'Paused',
        effect: 'No new reports can be sent. Reports already sent stay visible, and the form says so rather than failing.',
      },
    ],
  },
  'issues.reporting_scope': {
    kind: 'choice',
    label: 'Who can report',
    help: 'Narrow this only against brigading or a harassment campaign. Consider pausing instead if the problem is moderation capacity.',
    choices: [
      {
        value: 'any_ward',
        label: 'Any ward',
        effect: 'Anyone signed in with a verified email can report about any published ward.',
      },
      {
        value: 'saved_wards_only',
        label: 'Saved wards only',
        effect:
          'Only wards saved to the reporter’s own account, and only after the cooldown below. Reports already sent are not affected.',
      },
    ],
  },
  'issues.saved_ward_cooldown_hours': {
    kind: 'hours',
    label: 'Saved-ward cooldown',
    help: 'How long a ward must have been saved before it can be reported about. Read only while “Saved wards only” is in force. Zero means the ward must be saved, but not in advance.',
    min: 0,
    max: 720,
  },
};

export function shapeOf(key: string): SettingShape | null {
  return SHAPES[key] ?? null;
}

/**
 * A stored value in the words the screen uses for it.
 *
 * Falls back to the raw value rather than to "unknown": a setting this build
 * has no shape for is one a newer API added, and showing what it holds is
 * more use to an operator than hiding it.
 */
export function valueLabel(key: string, value: unknown): string {
  const shape = shapeOf(key);

  if (shape?.kind === 'choice') {
    return shape.choices.find((choice) => choice.value === value)?.label ?? String(value);
  }

  if (shape?.kind === 'hours') {
    return `${String(value)} hours`;
  }

  return String(value);
}

/** The sentence the confirmation dialog states (§12.4). */
export function effectOf(key: string, value: unknown): string {
  const shape = shapeOf(key);

  if (shape?.kind === 'choice') {
    return shape.choices.find((choice) => choice.value === value)?.effect ?? '';
  }

  if (shape?.kind === 'hours') {
    return value === 0
      ? 'A ward can be reported about as soon as it is saved, while “Saved wards only” is in force.'
      : `A newly saved ward can be reported about ${String(value)} hours after it is saved, while “Saved wards only” is in force.`;
  }

  return '';
}

/** The reason the endpoint and the audit trail both require (§12.4). */
export const MIN_REASON = 10;

export function reasonProblem(reason: string): string | null {
  return reason.trim().length < MIN_REASON
    ? `Say why, in at least ${MIN_REASON} characters. It goes in the audit trail.`
    : null;
}
