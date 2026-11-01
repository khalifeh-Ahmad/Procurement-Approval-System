'use client';

import Link from 'next/link';
import { useEffect, useState } from 'react';
import { invalidProps } from '@/components/FieldError';
import { api } from '@/lib/api/endpoints';
import type { Supplier } from '@/lib/api/types';

type Choice = { id: number; name: string };

/**
 * Pick a supplier from the shared supplier records. Typing searches the API (any part of the
 * name); the chosen supplier stays selectable even when a later search does not list it.
 */
export function SupplierPicker({
  id,
  value,
  onChange,
  errors,
  errorId,
}: {
  id: string;
  value: Choice | null;
  onChange: (supplier: Choice | null) => void;
  errors?: string[];
  errorId: string;
}) {
  const [search, setSearch] = useState('');
  const [results, setResults] = useState<{ suppliers: Supplier[]; total: number } | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let active = true;
    // Wait for a pause in typing before asking the API.
    const timer = setTimeout(
      () =>
        api
          .listSuppliers({ search: search.trim() })
          .then((page) => {
            if (!active) return;
            setResults({ suppliers: page.data, total: page.meta.total });
            setFailed(false);
          })
          .catch(() => active && setFailed(true)),
      search === '' ? 0 : 250,
    );

    return () => {
      active = false;
      clearTimeout(timer);
    };
  }, [search]);

  const listed = results?.suppliers ?? [];
  const options: Choice[] = value && !listed.some((s) => s.id === value.id) ? [value, ...listed] : listed;

  return (
    <div className="field supplier-picker">
      <label htmlFor={`${id}-search`}>Find supplier</label>
      <input
        id={`${id}-search`}
        type="search"
        value={search}
        placeholder="Type part of the name"
        onChange={(e) => setSearch(e.target.value)}
      />

      <label htmlFor={id}>Supplier</label>
      <select
        id={id}
        value={value?.id ?? ''}
        onChange={(e) => onChange(options.find((s) => String(s.id) === e.target.value) ?? null)}
        {...invalidProps(errors, errorId)}
      >
        <option value="">{results === null && !failed ? 'Loading suppliers…' : 'Choose a supplier'}</option>
        {options.map((supplier) => (
          <option key={supplier.id} value={supplier.id}>
            {supplier.name}
          </option>
        ))}
      </select>

      {failed && <p className="field-error">Could not load suppliers.</p>}
      {results && results.suppliers.length === 0 && (
        <p className="muted">
          No supplier matches. <Link href="/procurement/suppliers">Add one on the Suppliers page</Link>.
        </p>
      )}
      {results && results.total > results.suppliers.length && (
        <p className="muted">
          Showing {results.suppliers.length} of {results.total}. Type to narrow the list.
        </p>
      )}
    </div>
  );
}
