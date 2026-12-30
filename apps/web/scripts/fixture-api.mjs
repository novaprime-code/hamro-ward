/**
 * A stand-in for the read API, for the timing gate (docs/09 §9).
 *
 * WHY THIS EXISTS. The web CI job has no Laravel and no database, which is
 * why the accessibility and page-weight gates point `API_INTERNAL_URL` at a
 * dead port and confine themselves to pages that render without one. For
 * bytes that is sound: the client bundle and the font subsets a page fetches
 * do not depend on whether the data arrived.
 *
 * For timing it is not. Largest Contentful Paint is a question about
 * content, and a page whose fetch failed renders "we cannot show this right
 * now" (§17) — so timing it measures how fast this project draws its error
 * state. That number is real, and it is not the one §9 is asking about.
 *
 * So this serves the handful of public reads the gated pages make, from fixed
 * data, in-process. Not a mock of the API's behaviour — it knows nothing of
 * tenancy, provenance or publication rules — just enough shape for the pages
 * to have something to lay out.
 *
 * WHY THE LIST IS 753 ENTRIES. That is how many local levels Nepal has, and
 * the report page is handed all of them by its server component, whoever is
 * asking. A signed-out visitor cannot reach the picker, but the rows are
 * serialized into the document for them anyway: with this fixture the page is
 * a 231 KB document, against 37 KB for sign-in. A fixture of five would hide
 * the largest single thing on the heaviest page, which is the opposite of
 * what a timing gate is for.
 *
 * The names are generated rather than real. The gate measures what the
 * browser does with 753 rows; nothing here should be mistaken for data about
 * actual places (`D-030`: the seeders are this project's test data).
 */

import { createServer } from 'node:http';

const PROVINCES = [
  { ne: 'कोशी', en: 'Koshi' },
  { ne: 'मधेश', en: 'Madhesh' },
  { ne: 'बागमती', en: 'Bagmati' },
  { ne: 'गण्डकी', en: 'Gandaki' },
  { ne: 'लुम्बिनी', en: 'Lumbini' },
  { ne: 'कर्णाली', en: 'Karnali' },
  { ne: 'सुदूरपश्चिम', en: 'Sudurpashchim' },
];

const TYPES = ['metropolitan_city', 'sub_metropolitan_city', 'municipality', 'rural_municipality'];

/**
 * 753 generated local levels.
 *
 * Devanagari in the names on purpose: a Nepali page's layout cost is partly
 * the script it is setting, and a picker filled with Latin placeholder text
 * would shape and paint differently from the real thing.
 */
function localLevels() {
  const rows = [];

  for (let i = 0; i < 753; i += 1) {
    const province = PROVINCES[i % PROVINCES.length];
    const districtIndex = (i % 77) + 1;
    const slug = `place-${i + 1}`;

    rows.push({
      slug_path: `${province.en.toLowerCase()}/district-${districtIndex}/${slug}`,
      name: { ne: `स्थानीय तह ${i + 1}`, en: `Local Level ${i + 1}` },
      type: TYPES[i % TYPES.length],
      district: { ne: `जिल्ला ${districtIndex}`, en: `District ${districtIndex}` },
      province: { ne: province.ne, en: province.en },
      wards: 9 + (i % 24),
    });
  }

  return rows;
}

const LOCAL_LEVELS = localLevels();

/** Everything the API answers is wrapped in `data` (src/lib/api.ts). */
function json(response, body, status = 200) {
  const payload = JSON.stringify(body);

  response.writeHead(status, {
    'content-type': 'application/json',
    'content-length': Buffer.byteLength(payload),
    // The gate measures a cold render each time; a cached answer would make
    // the second page's numbers depend on the first page's.
    'cache-control': 'no-store',
  });
  response.end(payload);
}

export function startFixtureApi(port) {
  const server = createServer((request, response) => {
    const { pathname } = new URL(request.url, `http://localhost:${port}`);

    /*
     * Fortify's cookie endpoint. 204 with no body is what Laravel answers;
     * without it the page logs a failed request, and a failed request is a
     * request the gate would be timing.
     */
    if (pathname.startsWith('/sanctum/')) {
      response.writeHead(204);
      response.end();
      return;
    }

    /*
     * The signed-out answer: the report flow asks who is signed in before it
     * draws anything, and a visitor arriving from a ward page is nobody yet.
     *
     * A BROWSER'S CALLS DO NOT ARRIVE HERE, and why is worth writing down.
     * Next bakes `next.config.ts`'s rewrite destinations into
     * routes-manifest.json at BUILD time, so `/api/v1/*` from the browser
     * goes wherever `API_INTERNAL_URL` pointed when `next build` ran. CI
     * builds without one, so it points at the default 127.0.0.1:8000,
     * nothing answers, and the rewrite proxy returns 500. Only server
     * components, which read the variable per request, reach this fixture.
     *
     * The flow lands in the same place either way, because `fetchMe` reads
     * any non-200 as "nobody is signed in", so the gate does time the
     * sign-in gate a real visitor sees. But it gets there by a refused
     * connection rather than by this 401, and the next person to read a 500
     * in that job's console should find the reason here rather than deduce
     * it.
     *
     * Since `HW-E11-F02-T05` this 401 is load-bearing for what the gate
     * measures on that page: the report page asks here, from the server, and
     * renders the sign-in gatehouse from the answer. Make this branch answer
     * 200 and the gate stops timing the page a signed-out visitor sees.
     */
    if (pathname === '/api/v1/me') {
      json(response, { message: 'Unauthenticated.' }, 401);
      return;
    }

    if (pathname === '/api/v1/local-levels') {
      json(response, { data: LOCAL_LEVELS });
      return;
    }

    // A single local level, for a page that resolves one by its slug path.
    const detail = pathname.match(/^\/api\/v1\/local-levels\/(.+)$/);

    if (detail) {
      const found = LOCAL_LEVELS.find((row) => row.slug_path === detail[1]);

      if (found) {
        json(response, { data: { ...found, wards_list: [] } });
        return;
      }
    }

    // Anything else: the same 404 the real API would give, so a page that
    // asks for something this fixture does not know still takes its
    // not-found path rather than hanging.
    json(response, { message: 'Not Found' }, 404);
  });

  return new Promise((resolve) => {
    server.listen(port, '127.0.0.1', () => resolve(server));
  });
}
