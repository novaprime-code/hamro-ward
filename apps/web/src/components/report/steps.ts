/**
 * The four steps as one module, so that they are one download.
 *
 * ReportFlow loads this lazily. Were each step its own chunk, a citizen whose
 * connection dropped halfway would press Continue and get nothing; this way
 * the whole form has arrived by the time step 1 is on the screen.
 */
export { CategoryGrid } from '@/components/report/category-grid';
export { DetailsStep } from '@/components/report/details-step';
export { ReviewStep } from '@/components/report/review-step';
export { WardStep } from '@/components/report/ward-step';
