// A field's 422 messages, wired to its input through aria-describedby.

export type FieldErrors = Record<string, string[]>;

export function FieldError({ id, messages }: { id: string; messages?: string[] }) {
  return messages ? (
    <p id={id} className="field-error">
      {messages.join(' ')}
    </p>
  ) : null;
}

/** aria-invalid and aria-describedby for an input whose error is rendered by <FieldError id={errorId}>. */
export function invalidProps(messages: string[] | undefined, errorId: string) {
  return { 'aria-invalid': Boolean(messages), 'aria-describedby': messages ? errorId : undefined };
}
