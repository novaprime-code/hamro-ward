'use client';

import { useState } from 'react';

import { Alert, AlertDescription, AlertTitle } from '@workspace/ui/components/alert';
import { Button } from '@workspace/ui/components/button';
import { Checkbox } from '@workspace/ui/components/checkbox';
import { FieldLegend, FieldSet } from '@workspace/ui/components/field';
import { Input } from '@workspace/ui/components/input';
import { Label } from '@workspace/ui/components/label';
import { NativeSelect, NativeSelectOption } from '@workspace/ui/components/native-select';
import { RadioGroup, RadioGroupItem } from '@workspace/ui/components/radio-group';
import { cn } from '@workspace/ui/lib/utils';
import { formatNumber } from '@/i18n/config';
import type { Locale } from '@/i18n/config';
import { pick } from '@/lib/api';
import type { LocalLevelSummary } from '@/lib/api';
import type { SavedWard } from '@/lib/account-wards';
import { wardNumbers } from '@/lib/account-wards';
import {
  type Draft,
  fill,
  type Limits,
  type LocationChoice,
  named,
  type Reporting,
  type WardBlock,
  wardBlock,
  type WardChoice,
  wardLabel,
  whenAvailable,
} from '@/lib/report';

/** A saved ward as the draft stores it. Only for wards with a path and a number (`usable`). */
function choiceOf(ward: SavedWard): WardChoice {
  return {
    slugPath: ward.slug_path as string,
    wardNumber: ward.ward_number as number,
    localLevelName: ward.local_level.name,
    relationship: ward.relationship,
  };
}

/**
 * Step 1 — which ward, and where in it (09 §5.5).
 *
 * Saved wards come first, each labelled with its relationship, because the
 * citizen already told us which wards matter to them and making them search
 * again for one of those would be asking twice. A ward in a municipality that
 * is not open yet is shown and disabled, with the reason — hiding it would
 * look like the save had been lost.
 *
 * Location is asked for only after the ward, and only on a tap: the browser
 * prompt is a real interruption, and §5.5 is explicit that permission is
 * requested on tap rather than on arrival.
 *
 * Under `saved_wards_only` (12 §12.4) this step is also where the refusal
 * happens, and it happens HERE rather than on submit because rule 5 is
 * explicit: the restriction is shown before the citizen starts writing. A
 * ward still in cooldown is greyed out with the date it becomes usable; one
 * that is not saved at all offers the action that fixes it.
 *
 * The rule arrives with the form, so it is known for the chosen ward's
 * municipality and for the other saved wards in the same one. A saved ward
 * somewhere else is left alone until it is picked: its municipality has its
 * own setting, and guessing from this one's would grey a ward that is
 * perfectly reportable.
 */
export function WardStep({
  copy,
  locale,
  localLevels,
  saved,
  draft,
  limits,
  reporting,
  blocked,
  onChoose,
  onLocation,
}: {
  copy: Record<string, string>;
  locale: Locale;
  localLevels: LocalLevelSummary[];
  saved: SavedWard[];
  draft: Draft;
  limits: Limits | null;
  /** The chosen ward's municipality rule, once the form has answered. */
  reporting: Reporting | null;
  /** Why the chosen ward cannot be reported about, decided by the flow. */
  blocked: WardBlock | null;
  onChoose: (ward: WardChoice | null) => void;
  onLocation: (location: LocationChoice) => void;
}) {
  /*
   * Only the half-made choice is local state: a municipality picked whose ward
   * has not been picked yet. Once a ward is chosen the two selects read it back
   * out of the draft, because the draft is the one that decides.
   *
   * They used to hold the whole choice themselves, which meant a ward the
   * citizen had not typed into them was invisible: arriving from a ward page
   * with `?at=…&ward=4`, or pressing Back from step 2, left both selects saying
   * "Choose…" over a live Continue button — the form knew the answer and would
   * not say it.
   */
  const [pendingLevel, setPendingLevel] = useState('');
  const [locating, setLocating] = useState(false);
  const [locationNote, setLocationNote] = useState<string | null>(null);

  const drafted = localLevels.find((level) => level.slug_path === draft.ward?.slugPath) ?? null;
  const slugPath = drafted?.slug_path ?? pendingLevel;
  const wardNumber = drafted === null ? '' : String(draft.ward?.wardNumber ?? '');

  const chosenLevel = localLevels.find((level) => level.slug_path === slugPath) ?? null;
  const usable = saved.filter((ward) => ward.slug_path !== null && ward.ward_number !== null);
  const chosenSaved = usable.find(
    (ward) => ward.slug_path === draft.ward?.slugPath && ward.ward_number === draft.ward?.wardNumber,
  );

  function askForLocation() {
    setLocating(true);
    setLocationNote(null);

    navigator.geolocation.getCurrentPosition(
      (position) => {
        setLocating(false);
        setLocationNote(copy['ward.located']);
        onLocation({
          kind: 'coordinates',
          latitude: position.coords.latitude,
          longitude: position.coords.longitude,
          // Never on by default: the exact spot is published only if asked for.
          precise: false,
        });
      },
      () => {
        setLocating(false);
        setLocationNote(copy['ward.locationDenied']);
      },
      { enableHighAccuracy: true, timeout: 10_000 },
    );
  }

  /*
   * The municipality's rule, stated once at the top rather than repeated on
   * every row: it is a fact about the place, and a citizen who reads it
   * understands every greyed row below without being told five times.
   */
  const restricted = reporting?.requires_saved_ward === true;
  const place = named(draft.ward?.localLevelName ?? { ne: null, en: null }, locale);

  return (
    <div className="space-y-5">
      <h2 className="font-display text-[20px] font-bold">{copy['ward.title']}</h2>

      {restricted ? (
        <Alert>
          <AlertTitle>{copy['scope.title']}</AlertTitle>
          <AlertDescription className="space-y-1">
            <p>{fill(copy['scope.body'], { place })}</p>
            {reporting !== null && reporting.saved_ward_cooldown_hours > 0 ? (
              <p>
                {fill(copy['scope.cooldown'], {
                  hours: formatNumber(reporting.saved_ward_cooldown_hours, locale),
                })}
              </p>
            ) : null}
          </AlertDescription>
        </Alert>
      ) : null}

      {usable.length === 0 ? (
        <p className="text-sm text-muted-foreground">{copy['ward.none']}</p>
      ) : (
        <FieldSet>
          <FieldLegend id="saved-ward-legend">{copy['ward.saved']}</FieldLegend>
          <RadioGroup
            aria-labelledby="saved-ward-legend"
            value={chosenSaved?.id ?? ''}
            onValueChange={(id) => {
              const ward = usable.find((candidate) => candidate.id === id);

              if (ward !== undefined) {
                onChoose(choiceOf(ward));
              }
            }}
          >
            {usable.map((ward) => {
              const choice = choiceOf(ward);

              /*
               * Only rows in the municipality whose rule we have. The flow
               * fetched it for the chosen ward, so it is the right rule for
               * its neighbours and a guess anywhere else.
               */
              const sameMunicipality = reporting !== null && choice.slugPath === draft.ward?.slugPath;
              const cooling = sameMunicipality ? wardBlock(choice, saved, reporting) : null;
              const waiting = cooling?.code === 'in-cooldown' ? cooling.availableFrom : null;
              const selectable = ward.open && waiting === null;

              return (
                <Label
                  key={ward.id}
                  className={cn(
                    'items-start gap-3 rounded-control border border-border p-3 text-base font-normal',
                    !selectable && 'border-dashed opacity-70',
                  )}
                >
                  <RadioGroupItem value={ward.id} disabled={!selectable} className="mt-0.5" />
                  <span>
                    {wardLabel(choice, locale, copy)}
                    {ward.open ? null : (
                      <span className="block text-sm text-muted-foreground">{copy['ward.notOpen']}</span>
                    )}
                    {/*
                      §5.5: "greyed out with Available from [date, time]". The
                      date, not "later": a citizen told to come back at some
                      point does not come back.
                    */}
                    {waiting === null ? null : (
                      <span className="block text-sm text-muted-foreground">
                        {fill(copy['scope.inCooldown'], { when: whenAvailable(waiting, locale) })}
                      </span>
                    )}
                  </span>
                </Label>
              );
            })}
          </RadioGroup>
        </FieldSet>
      )}

      <div className="space-y-2 border-t border-border pt-4">
        <p className="text-sm font-medium">{copy['ward.another']}</p>
        <p className="text-sm text-muted-foreground">{copy['ward.anotherHelp']}</p>

        <div className="grid gap-2 sm:grid-cols-2">
          <NativeSelect
            aria-label={copy['wards.municipality']}
            value={slugPath}
            onChange={(event) => {
              setPendingLevel(event.target.value);
              onChoose(null);
            }}
          >
            <NativeSelectOption value="">{copy['wards.choose']}</NativeSelectOption>
            {localLevels.map((level) => (
              <NativeSelectOption key={level.slug_path} value={level.slug_path}>
                {pick(level.name, locale)}
              </NativeSelectOption>
            ))}
          </NativeSelect>

          <NativeSelect
            aria-label={copy['wards.wardNumber']}
            value={wardNumber}
            disabled={chosenLevel === null}
            onChange={(event) => {
              if (chosenLevel === null || event.target.value === '') {
                onChoose(null);

                return;
              }

              onChoose({
                slugPath: chosenLevel.slug_path,
                wardNumber: Number(event.target.value),
                localLevelName: chosenLevel.name,
              });
            }}
          >
            <NativeSelectOption value="">{copy['wards.choose']}</NativeSelectOption>
            {wardNumbers(chosenLevel?.wards ?? 0).map((number) => (
              <NativeSelectOption key={number} value={number}>
                {formatNumber(number, locale)}
              </NativeSelectOption>
            ))}
          </NativeSelect>
        </div>
      </div>

      {blocked === null ? null : (
        <Alert variant="destructive">
          <AlertTitle>{copy['scope.blockedTitle']}</AlertTitle>
          <AlertDescription className="space-y-2">
            {blocked.code === 'in-cooldown' ? (
              <p>{fill(copy['scope.inCooldown'], { when: whenAvailable(blocked.availableFrom, locale) })}</p>
            ) : (
              <>
                <p>{copy['scope.notSaved']}</p>
                {/*
                  The action that fixes it, not only the refusal. Saving the
                  ward is a different screen, and a citizen sent away with no
                  link does not find it.
                */}
                <Button asChild variant="outline" size="sm">
                  <a href={`/${locale}/account/wards`}>{copy['scope.addWard']}</a>
                </Button>
              </>
            )}
          </AlertDescription>
        </Alert>
      )}

      {draft.ward === null || blocked !== null ? null : (
        <div className="space-y-2 border-t border-border pt-4">
          <p className="text-sm font-medium">{copy['ward.location']}</p>
          <p className="text-sm text-muted-foreground">{copy['ward.locationHelp']}</p>

          <div className="flex flex-wrap gap-2">
            <Button type="button" variant="outline" disabled={locating} onClick={askForLocation}>
              {locating ? copy['ward.locating'] : copy['ward.useLocation']}
            </Button>
            {draft.location.kind === 'none' ? null : (
              <Button type="button" variant="outline" onClick={() => onLocation({ kind: 'none' })}>
                {copy['ward.clearLocation']}
              </Button>
            )}
          </div>

          {locationNote === null ? null : <p className="text-sm text-muted-foreground">{locationNote}</p>}

          {draft.location.kind === 'coordinates' ? (
            <Label className="items-start gap-3 text-base font-normal">
              <Checkbox
                className="mt-0.5"
                checked={draft.location.precise}
                onCheckedChange={(checked) =>
                  onLocation(
                    draft.location.kind === 'coordinates'
                      ? { ...draft.location, precise: checked === true }
                      : draft.location,
                  )
                }
              />
              <span>
                {copy['ward.precise']}
                <span className="block text-sm text-muted-foreground">{copy['ward.preciseHelp']}</span>
              </span>
            </Label>
          ) : (
            <Input
              aria-label={copy['ward.describe']}
              placeholder={copy['ward.placePlaceholder']}
              maxLength={limits?.location_text_max ?? 200}
              value={draft.location.kind === 'described' ? draft.location.text : ''}
              onChange={(event) =>
                onLocation(event.target.value === '' ? { kind: 'none' } : { kind: 'described', text: event.target.value })
              }
            />
          )}
        </div>
      )}
    </div>
  );
}
