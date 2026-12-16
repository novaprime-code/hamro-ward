import { SettingsPanel } from '@/components/staff/settings-panel';

/**
 * /settings — the platform defaults (HW-E30-F02-T04, 09 §6).
 *
 * Deliberately not a municipality chooser like /moderation: these settings
 * are about no municipality in particular, and the switcher in the shell is
 * how an operator goes from here to one.
 */
export const metadata = { title: 'Settings' };

export default function PlatformSettings() {
  return <SettingsPanel tenantKey={null} />;
}
