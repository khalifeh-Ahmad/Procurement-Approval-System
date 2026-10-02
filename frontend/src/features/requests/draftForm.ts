import type { DraftInput, EmployeeRequestDetail } from '@/lib/api/types';

// The editor keeps raw text; this converts it to the contract's draft body. A draft may be
// empty or incomplete, so nothing here is "required": completeness is checked by the API on
// submit (422 SUBMISSION_INCOMPLETE). The only client check is that a quantity is a number
// at all, because free text cannot be sent as the integer the API expects.

export interface DraftFormItem {
  key: string;
  description: string;
  quantity: string;
}

export interface DraftForm {
  title: string;
  justification: string;
  currency: string;
  items: DraftFormItem[];
}

let nextKey = 0;
export const newItem = (description = '', quantity = ''): DraftFormItem => ({
  key: `item-${++nextKey}`,
  description,
  quantity,
});

export const emptyForm = (): DraftForm => ({ title: '', justification: '', currency: '', items: [newItem()] });

export function formFromRequest(request: EmployeeRequestDetail): DraftForm {
  return {
    title: request.title ?? '',
    justification: request.justification ?? '',
    currency: request.currency ?? '',
    items: request.items.map((item) => newItem(item.description ?? '', item.quantity === null ? '' : String(item.quantity))),
  };
}

const orNull = (value: string): string | null => (value.trim() === '' ? null : value);

/** Errors are keyed like the API's (`items.0.quantity`) so both show in the same place. */
export function toDraftInput(form: DraftForm): { input: DraftInput; errors: Record<string, string[]> } {
  const errors: Record<string, string[]> = {};

  const items = form.items.map((item, index) => {
    const raw = item.quantity.trim();
    let quantity: number | null = null;

    if (raw !== '') {
      if (/^\d+$/.test(raw) && Number.isSafeInteger(Number(raw))) quantity = Number(raw);
      else errors[`items.${index}.quantity`] = [`Item ${index + 1}: enter the quantity as a whole number.`];
    }

    return { description: orNull(item.description), quantity };
  });

  return {
    input: { title: orNull(form.title), justification: orNull(form.justification), currency: orNull(form.currency), items },
    errors,
  };
}
