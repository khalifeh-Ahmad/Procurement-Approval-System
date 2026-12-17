'use client';

import { useEffect, useId, useRef, useState, type KeyboardEvent, type MouseEvent } from 'react';
import type { OverviewMonth } from '@/lib/api/types';
import { CountUp } from './CountUp';
import { formatLongMonth, formatShortMonth } from './overviewFormat';

type Period = 6 | 12;
const PERIODS: Period[] = [6, 12];

// Plot geometry in px. The SVG is drawn at its measured width, so text and strokes never stretch.
const LEFT = 36;
const RIGHT = 16;
const TOP = 10;
const AXIS = 28;
const TIP_WIDTH = 176;
const TIP_GAP = 12;

const decided = (month: OverviewMonth) => month.approved + month.rejected;
const sum = (months: OverviewMonth[], value: (month: OverviewMonth) => number) =>
  months.reduce((total, month) => total + value(month), 0);

/** Submitted and decided requests per month, for the last 6 or 12 months of `monthly`. */
export function OverviewChart({ monthly }: { monthly: OverviewMonth[] }) {
  const [period, setPeriod] = useState<Period>(12);
  const [active, setActive] = useState<number | null>(null);
  const [width, setWidth] = useState(640);
  const plotRef = useRef<HTMLDivElement>(null);
  const id = useId();

  useEffect(() => {
    if (!plotRef.current || typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(([entry]) => setWidth(entry.contentRect.width));
    observer.observe(plotRef.current);
    return () => observer.disconnect();
  }, []);

  // After a tap there is no "pointer left": a tap anywhere else closes the tooltip.
  useEffect(() => {
    if (active === null) return;
    const close = (event: PointerEvent) => {
      if (!plotRef.current?.contains(event.target as Node)) setActive(null);
    };
    document.addEventListener('pointerdown', close);
    return () => document.removeEventListener('pointerdown', close);
  }, [active]);

  const months = monthly.slice(-period);
  const last = months.length - 1;
  const submittedTotal = sum(months, (m) => m.submitted);
  const decidedTotal = sum(months, decided);
  const isEmpty = submittedTotal + decidedTotal === 0;

  const height = width < 536 ? 180 : 210;
  const scale = scaleFor(months, width, height);

  const monthName = (index: number) => `${formatLongMonth(months[index].month)}${index === last ? ', so far' : ''}`;

  function pointAt(event: MouseEvent<HTMLElement>) {
    const x = event.clientX - event.currentTarget.getBoundingClientRect().left;
    setActive(Math.min(last, Math.max(0, Math.round((x - LEFT) / scale.step))));
  }

  function handleKey(event: KeyboardEvent) {
    // Leave browser shortcuts such as Alt+Left (back) alone.
    if (event.altKey || event.ctrlKey || event.metaKey) return;
    const from = active ?? last + 1;
    const next: Record<string, number | null> = {
      ArrowLeft: Math.max(0, from - 1),
      ArrowRight: Math.min(last, from + 1),
      Home: 0,
      End: last,
      Escape: null,
    };
    if (!(event.key in next)) return;
    event.preventDefault();
    setActive(next[event.key]);
  }

  return (
    <section className="card overview-chart" aria-labelledby={`${id}-heading`}>
      <div className="panel-head">
        <h2 id={`${id}-heading`}>Requests over time</h2>
        <div className="segmented" role="group" aria-label="Period">
          {PERIODS.map((value) => (
            <button
              key={value}
              type="button"
              aria-pressed={period === value}
              aria-label={`${value}M, last ${value} months`}
              onClick={() => {
                setPeriod(value);
                setActive(null);
              }}
            >
              {value}M
            </button>
          ))}
        </div>
      </div>

      <p className="hero">
        <strong>
          <CountUp value={submittedTotal} />
        </strong>{' '}
        submitted in {period} months · {decidedTotal} decided
      </p>

      <p className="legend" aria-hidden="true">
        <span className="legend-submitted">Submitted</span>
        <span className="legend-decided">Decided</span>
      </p>

      <div
        ref={plotRef}
        className="chart-plot"
        {...(!isEmpty && {
          role: 'group',
          tabIndex: 0,
          'aria-label': `Requests over time, last ${period} months: ${submittedTotal} submitted, ${decidedTotal} decided. Use the arrow keys to read each month.`,
          onKeyDown: handleKey,
          onBlur: () => setActive(null),
          onClick: pointAt,
          onPointerMove: (event) => event.pointerType === 'mouse' && pointAt(event),
          onPointerLeave: (event) => event.pointerType === 'mouse' && setActive(null),
        })}
      >
        <svg width={width} height={TOP + height + AXIS} aria-hidden="true">
          <defs>
            <linearGradient id={`${id}-area`} x1="0" y1="0" x2="0" y2="1">
              <stop offset="0" className="chart-area-from" />
              <stop offset="1" className="chart-area-to" />
            </linearGradient>
            <clipPath id={`${id}-reveal`}>
              <rect className="chart-reveal" width={width} height={TOP + height + 4} />
            </clipPath>
          </defs>

          {/* Both periods are drawn, so switching is a cross-fade. */}
          {PERIODS.map((value) => (
            <Series
              key={value}
              months={monthly.slice(-value)}
              width={width}
              height={height}
              shown={value === period}
              fill={`url(#${id}-area)`}
              clip={`url(#${id}-reveal)`}
            />
          ))}

          {active !== null && (
            <g>
              <line className="chart-cursor" x1={scale.x(active)} x2={scale.x(active)} y1={TOP} y2={TOP + height} />
              <circle className="chart-dot-decided" cx={scale.x(active)} cy={scale.y(decided(months[active]))} r="4" />
              <circle className="chart-dot-submitted" cx={scale.x(active)} cy={scale.y(months[active].submitted)} r="4" />
            </g>
          )}
        </svg>

        {isEmpty && <p className="chart-empty">No requests in this period.</p>}

        <div aria-live="polite">
          {active !== null && (
            <div className="chart-tip" style={{ width: TIP_WIDTH, transform: `translateX(${tipLeft(scale.x(active), width)}px)` }}>
              <p>{monthName(active)}</p>
              <dl>
                <dt>Submitted</dt>
                <dd>{months[active].submitted}</dd>
                <dt>Approved</dt>
                <dd>{months[active].approved}</dd>
                <dt>Rejected</dt>
                <dd>{months[active].rejected}</dd>
              </dl>
            </div>
          )}
        </div>
      </div>

      <div className="visually-hidden">
        <table>
          <caption>Requests over time, last {period} months</caption>
          <thead>
            <tr>
              <th scope="col">Month</th>
              <th scope="col">Submitted</th>
              <th scope="col">Approved</th>
              <th scope="col">Rejected</th>
            </tr>
          </thead>
          <tbody>
            {months.map((month, index) => (
              <tr key={month.month}>
                <th scope="row">{monthName(index)}</th>
                <td>{month.submitted}</td>
                <td>{month.approved}</td>
                <td>{month.rejected}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </section>
  );
}

function Series({
  months,
  width,
  height,
  shown,
  fill,
  clip,
}: {
  months: OverviewMonth[];
  width: number;
  height: number;
  shown: boolean;
  fill: string;
  clip: string;
}) {
  const { top, step, x, y } = scaleFor(months, width, height);
  const last = months.length - 1;
  const points = (value: (month: OverviewMonth) => number) => months.map((month, i): Point => [x(i), y(value(month))]);
  const submitted = curve(points((m) => m.submitted));
  // Narrow plots label every second month, counting back from the current one.
  const every = step < 36 ? 2 : 1;

  return (
    <g className="chart-series" data-shown={shown}>
      {[0, top / 2, top].map((value) => (
        <g key={value}>
          <line className="chart-grid" x1={LEFT} x2={x(last)} y1={y(value)} y2={y(value)} />
          <text x={LEFT - 12} y={y(value)} dy="0.35em" textAnchor="end">
            {value}
          </text>
        </g>
      ))}
      {months.map(
        (month, i) =>
          (last - i) % every === 0 && (
            <text key={month.month} x={x(i)} y={TOP + height + 22} textAnchor="middle">
              {formatShortMonth(month.month)}
            </text>
          ),
      )}
      {sum(months, (m) => m.submitted + decided(m)) > 0 && (
        <g clipPath={clip}>
          <path className="chart-area" d={`${submitted}L${x(last)},${y(0)}L${x(0)},${y(0)}Z`} fill={fill} />
          {/* The dashes go on top: where both lines run together, both stay visible. */}
          <path className="chart-submitted" d={submitted} />
          <path className="chart-decided" d={curve(points(decided))} />
        </g>
      )}
    </g>
  );
}

function scaleFor(months: OverviewMonth[], width: number, height: number) {
  const top = axisTop(Math.max(...months.flatMap((m) => [m.submitted, decided(m)])));
  const step = Math.max(1, width - LEFT - RIGHT) / (months.length - 1);
  return { top, step, x: (index: number) => LEFT + index * step, y: (value: number) => TOP + height * (1 - value / top) };
}

/** An even, round number at or above `max`, so the middle grid line is a whole number too. */
function axisTop(max: number): number {
  const unit = max < 10 ? 2 : 10 ** Math.floor(Math.log10(max));
  return Math.max(4, Math.ceil(max / unit) * unit);
}

/** Right of the month, or left of it when there is no room. */
function tipLeft(x: number, width: number): number {
  return x + TIP_GAP + TIP_WIDTH <= width ? x + TIP_GAP : Math.max(0, x - TIP_GAP - TIP_WIDTH);
}

type Point = [x: number, y: number];

/**
 * A smooth path through evenly spaced points that never goes above or below its neighbouring
 * values (monotone cubic interpolation), so the line cannot dip under zero.
 */
function curve(points: Point[]): string {
  const step = points[1][0] - points[0][0];
  const slopes = points.slice(1).map(([, y], i) => (y - points[i][1]) / step);
  const inner = slopes.slice(1).map((after, i) => {
    const before = slopes[i];
    if (before * after <= 0) return 0;
    return 2 * Math.sign(after) * Math.min(Math.abs(before), Math.abs(after), Math.abs(before + after) / 4);
  });
  const end = (slope: number, tangent: number) => (3 * slope - tangent) / 2;
  const tangents = [end(slopes[0], inner[0]), ...inner, end(slopes[slopes.length - 1], inner[inner.length - 1])];

  const third = step / 3;
  return points
    .map(([x, y], i) => {
      if (i === 0) return `M${x},${y}`;
      const [fromX, fromY] = points[i - 1];
      return `C${fromX + third},${fromY + third * tangents[i - 1]} ${x - third},${y - third * tangents[i]} ${x},${y}`;
    })
    .join('');
}
