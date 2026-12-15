import type { LucideIcon } from 'lucide-react';
import {
  Bus,
  CircleHelp,
  Construction,
  Droplets,
  HeartPulse,
  Lamp,
  Landmark,
  School,
  Shield,
  Trash2,
  Trees,
  Waves,
  Wheat,
  Zap,
} from 'lucide-react';

/**
 * The icons the issue catalogue names (docs/05 §6.1, IssueCategorySeeder).
 *
 * Named imports, not `import * as Icons`: the namespace form defeats
 * tree-shaking and put the whole of lucide — 172 kB — into the report route.
 * These fourteen cost about 2 kB.
 *
 * A lookup rather than a cast, so a category the catalogue adds later renders
 * as its label alone instead of throwing. The icon is never the only signal
 * (project instructions §3, NFR-ACC-01); every place that draws one draws the
 * label beside it.
 *
 * Shared by the report form's tiles (a client component) and the public issue
 * list (a server one), which is why it lives here rather than in either.
 */
export const CATEGORY_ICONS: Record<string, LucideIcon> = {
  construction: Construction,
  waves: Waves,
  droplets: Droplets,
  'trash-2': Trash2,
  lamp: Lamp,
  zap: Zap,
  school: School,
  'heart-pulse': HeartPulse,
  bus: Bus,
  shield: Shield,
  trees: Trees,
  wheat: Wheat,
  landmark: Landmark,
  'circle-help': CircleHelp,
};

export function iconFor(name: string | null): LucideIcon | null {
  return name === null ? null : (CATEGORY_ICONS[name] ?? null);
}
