'use client';

import { useEffect, useState } from 'react';

const DURATION = 900;

const still = () =>
  typeof window.matchMedia !== 'function' || window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/**
 * Counts from 0 to `value` once, when it first appears; a later `value` is shown at once. While it
 * counts, assistive technology reads the final value.
 */
export function CountUp({ value }: { value: number }) {
  const [progress, setProgress] = useState(() => (still() ? 1 : 0));

  useEffect(() => {
    if (still()) return;
    let start: number | undefined;
    let frame = requestAnimationFrame(function tick(now) {
      start ??= now;
      const elapsed = Math.min(1, (now - start) / DURATION);
      setProgress(1 - (1 - elapsed) ** 3);
      if (elapsed < 1) frame = requestAnimationFrame(tick);
    });
    return () => cancelAnimationFrame(frame);
  }, []);

  if (progress === 1) return <>{value}</>;

  // The final value, transparent, holds its width so the text beside it does not shift.
  return (
    <span className="count-up">
      <span className="count-up-final">{value}</span>
      <span aria-hidden="true">{Math.round(value * progress)}</span>
    </span>
  );
}
