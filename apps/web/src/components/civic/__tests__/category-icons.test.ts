import { describe, expect, it } from 'vitest';

import { CATEGORY_ICONS } from '@/components/civic/category-icon';

/**
 * The icon names the catalogue ships (docs/05 §6.1, IssueCategorySeeder).
 *
 * Listed here so a typo in the map — `trash2` for `trash-2` — is a failing
 * test rather than one tile that quietly loses its icon on a screen nobody
 * opens in review. A name the catalogue adds later still renders without an
 * icon rather than breaking, which is why the map is a lookup and not a cast.
 */
const SHIPPED = [
  'construction',
  'waves',
  'droplets',
  'trash-2',
  'lamp',
  'zap',
  'school',
  'heart-pulse',
  'bus',
  'shield',
  'trees',
  'wheat',
  'landmark',
  'circle-help',
];

describe('category icons', () => {
  it('has a component for every icon the catalogue names', () => {
    expect(SHIPPED.filter((name) => CATEGORY_ICONS[name] === undefined)).toEqual([]);
  });

  it('ships only what the catalogue asks for', () => {
    // A stray icon here is a kilobyte nobody asked for on a slow connection.
    expect(Object.keys(CATEGORY_ICONS).sort()).toEqual([...SHIPPED].sort());
  });
});
