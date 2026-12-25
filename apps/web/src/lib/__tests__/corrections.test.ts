import { describe, expect, it } from 'vitest';

import {
  MAX_MESSAGE,
  correctionsHref,
  municipalityFromPath,
  pageFromQuery,
  remainingMessage,
} from '@/lib/corrections';

describe('municipalityFromPath', () => {
  it('reads the municipality out of the pages that carry one', () => {
    expect(municipalityFromPath('/ne/palika/bagmati/kathmandu/himal')).toBe('bagmati/kathmandu/himal');
    expect(municipalityFromPath('/ne/ward/bagmati/kathmandu/himal/4')).toBe('bagmati/kathmandu/himal');
    expect(municipalityFromPath('/en/person/bagmati/kathmandu/himal/some-person')).toBe(
      'bagmati/kathmandu/himal',
    );
    expect(municipalityFromPath('/ne/source/bagmati/kathmandu/himal/ward_office/abc')).toBe(
      'bagmati/kathmandu/himal',
    );
  });

  it('gives up on the pages that belong to no municipality', () => {
    // Not a fallback: the correction has to reach somebody's queue, and on
    // these pages only the reader knows whose.
    for (const path of ['/ne', '/ne/about', '/ne/privacy', '/ne/sources', '/ne/search?q=x']) {
      expect(municipalityFromPath(path)).toBeNull();
    }
  });

  it('gives up on a report page, whose code the API alone can resolve', () => {
    // The code names a municipality, but the mapping lives in the API, and
    // a round trip before the form can be drawn is a worse trade than one
    // extra tap on the rarest page this form is reached from.
    expect(municipalityFromPath('/ne/issue/5f3a-7K2MQ9XW4R')).toBeNull();
  });

  it('ignores a path whose first segment is not a locale', () => {
    expect(municipalityFromPath('/palika/bagmati/kathmandu/himal')).toBeNull();
  });

  it('ignores a municipality path that is missing a part', () => {
    expect(municipalityFromPath('/ne/palika/bagmati/kathmandu')).toBeNull();
    expect(municipalityFromPath('/ne/ward')).toBeNull();
  });

  it('reads a path that carries a query string or a fragment', () => {
    expect(municipalityFromPath('/ne/ward/bagmati/kathmandu/himal/4?from=home')).toBe(
      'bagmati/kathmandu/himal',
    );
    expect(municipalityFromPath('/ne/palika/bagmati/kathmandu/himal#wards')).toBe(
      'bagmati/kathmandu/himal',
    );
  });
});

describe('correctionsHref', () => {
  it('carries the page it came from', () => {
    expect(correctionsHref('ne', '/ne/ward/bagmati/kathmandu/himal/4')).toBe(
      '/ne/corrections?page=%2Fne%2Fward%2Fbagmati%2Fkathmandu%2Fhimal%2F4',
    );
  });

  it('encodes a page whose path would otherwise end the query', () => {
    expect(correctionsHref('en', '/en/search?q=सडक&page=2')).toContain('%3Fq%3D');
  });
});

describe('pageFromQuery', () => {
  it('takes a path on this site', () => {
    expect(pageFromQuery('/ne/about')).toBe('/ne/about');
  });

  it('refuses anything that is not one', () => {
    // `//evil.example` is the one that matters: a browser reads a leading
    // double slash as a protocol-relative URL, so it is not a path however
    // much it looks like one.
    for (const value of ['//evil.example', 'https://evil.example', 'ne/about', '', undefined]) {
      expect(pageFromQuery(value)).toBeNull();
    }
  });

  it('refuses a path long enough to be a payload rather than a page', () => {
    expect(pageFromQuery(`/${'a'.repeat(3000)}`)).toBeNull();
  });

  it('takes the first when a query string repeats the parameter', () => {
    expect(pageFromQuery(['/ne/about', '//evil.example'])).toBe('/ne/about');
  });
});

describe('remainingMessage', () => {
  it('counts what is left', () => {
    expect(remainingMessage('')).toBe(MAX_MESSAGE);
    expect(remainingMessage('abc')).toBe(MAX_MESSAGE - 3);
  });

  it('counts Devanagari the way a reader does, not the way bytes do', () => {
    // 'नेपाल' is five characters and fifteen bytes. A counter that said
    // fifteen would tell a Nepali reader their sentence is three times as
    // long as it is.
    expect(remainingMessage('नेपाल')).toBe(MAX_MESSAGE - 5);
  });
});
