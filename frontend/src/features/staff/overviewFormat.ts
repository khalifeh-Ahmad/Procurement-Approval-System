// Display text for the staff Overview.

const DAY = 24 * 60 * 60 * 1000;

const dayMonth = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric' });
const shortMonth = new Intl.DateTimeFormat(undefined, { month: 'short', timeZone: 'UTC' });
const longMonth = new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric', timeZone: 'UTC' });

// "2026-12" is a UTC month: parsed and formatted in UTC, so no time zone can shift it.
const utcMonth = (month: string) => new Date(`${month}-01T00:00:00Z`);

export const formatDay = (iso: string) => dayMonth.format(new Date(iso));
export const formatShortMonth = (month: string) => shortMonth.format(utcMonth(month));
export const formatLongMonth = (month: string) => longMonth.format(utcMonth(month));

/** "18250.00" → "18,250.00". Works on the string: an amount is never parsed into a number. */
export function groupThousands(amount: string): string {
  const [whole, decimals] = amount.split('.');
  const grouped = whole.replace(/\B(?=(\d{3})+$)/g, ',');
  return decimals === undefined ? grouped : `${grouped}.${decimals}`;
}

/** The local calendar date as a day number. Built in UTC, where every day has 24 hours whatever the clocks do. */
function localDay(time: number): number {
  const date = new Date(time);
  return Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()) / DAY;
}

/** Local calendar days between two moments: 0 is today, 1 is yesterday even if it was an hour ago. */
export const daysSince = (iso: string, now: number) => Math.max(0, localDay(now) - localDay(Date.parse(iso)));

export const formatDays = (days: number) => (days === 1 ? '1 day' : `${days} days`);
