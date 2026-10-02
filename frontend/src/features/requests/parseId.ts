/** Route ids are digits only; anything else is a 404 without asking the API. */
export function parseId(raw: string | string[] | undefined): number | null {
  return typeof raw === 'string' && /^[1-9]\d{0,14}$/.test(raw) ? Number(raw) : null;
}
