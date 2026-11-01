import type { Item } from '@/lib/api/types';

export function ItemsTable({ items }: { items: Item[] }) {
  return (
    <section className="card" aria-labelledby="items-heading">
      <h2 id="items-heading">Items</h2>
      {items.length === 0 ? (
        <p className="muted">No items yet.</p>
      ) : (
        <table className="items-table">
          <thead>
            <tr>
              <th scope="col">Description</th>
              <th scope="col" className="numeric">
                Quantity
              </th>
            </tr>
          </thead>
          <tbody>
            {items.map((item) => (
              <tr key={item.id}>
                <td>{item.description ?? <span className="muted">No description</span>}</td>
                <td className="numeric">{item.quantity ?? <span className="muted">—</span>}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </section>
  );
}
