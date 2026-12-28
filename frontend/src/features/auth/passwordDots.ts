// The password's dots leave the field: they fall when the login is refused and gather into a check
// mark when it is accepted. Decoration only: the elements are aria-hidden, take no clicks, and hold
// nothing but the number of dots the field was already showing.

interface Dot {
  element: HTMLElement;
  x: number;
  y: number;
  vx: number;
  vy: number;
}

interface Lifted {
  layer: HTMLElement;
  dots: Dot[];
  radius: number;
}

const GRAVITY = 2400;
const BOUNCE = 0.32;
const ROLL = 620;
/** Seconds after which the dots shrink away, wherever they are. */
const FALL_TIME = 2.1;

export const motionAllowed = () =>
  typeof window.matchMedia === 'function' && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/** Where the field draws its dots, measured from its own font. Call before the field is cleared. */
function liftDots(card: HTMLElement, input: HTMLInputElement): Lifted {
  card.querySelector('.login-dots')?.remove();

  const style = getComputedStyle(input);
  const context = document.createElement('canvas').getContext('2d');
  if (context) context.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
  const bullet = context?.measureText('•');
  const advance = (bullet?.width || 8) + (parseFloat(style.letterSpacing) || 0);
  const radius = bullet ? (bullet.actualBoundingBoxRight + bullet.actualBoundingBoxLeft) / 2 : 3;
  // The bullet sits a little off the middle of the line, by an amount that depends on the font.
  const drop = bullet
    ? (bullet.fontBoundingBoxAscent - bullet.fontBoundingBoxDescent) / 2 -
      (bullet.actualBoundingBoxAscent - bullet.actualBoundingBoxDescent) / 2
    : 0;

  const origin = card.getBoundingClientRect();
  const field = input.getBoundingClientRect();
  const left = field.left - origin.left - card.clientLeft + input.clientLeft + parseFloat(style.paddingLeft);
  const room = input.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
  const count = Math.min(input.value.length, Math.max(0, Math.floor(room / advance)));

  const layer = document.createElement('div');
  layer.className = 'login-dots';
  layer.setAttribute('aria-hidden', 'true');

  const dots = Array.from({ length: count }, (_, i): Dot => {
    const element = document.createElement('span');
    element.style.width = element.style.height = `${radius * 2}px`;
    layer.append(element);
    return {
      element,
      x: left + advance * i + (bullet?.width || 8) / 2,
      y: field.top - origin.top - card.clientTop + field.height / 2 + drop,
      vx: 20 + Math.random() * 150,
      vy: -Math.random() * 90,
    };
  });

  card.append(layer);
  dots.forEach((dot) => place(dot, radius));
  return { layer, dots, radius };
}

const at = ({ x, y }: Pick<Dot, 'x' | 'y'>, radius: number, scale = 1) =>
  `translate(${x - radius}px, ${y - radius}px) scale(${scale})`;

const place = (dot: Dot, radius: number, scale = 1) => {
  dot.element.style.transform = at(dot, radius, scale);
};

/** Out of the field, onto the button, off its right end, along the bottom of the card, gone. */
export function dropDots(card: HTMLElement, input: HTMLInputElement, button: HTMLElement) {
  const { layer, dots, radius } = liftDots(card, input);
  let previous: number | null = null;
  let elapsed = 0;

  function step(now: number) {
    if (!layer.isConnected) return; // logged in, left the page, or dropped again

    const since = previous === null ? 0 : (now - previous) / 1000;
    previous = now;
    elapsed += since;
    // Small steps, so a slow frame cannot carry a dot through the button.
    const passed = Math.min(since, 0.05);

    // Read every frame: the error text may have moved the button.
    const pill = {
      left: button.offsetLeft,
      right: button.offsetLeft + button.offsetWidth,
      y: button.offsetTop + button.offsetHeight / 2,
      half: button.offsetHeight / 2,
    };
    for (let n = 0; n < 4; n++) advanceDots(dots, passed / 4, radius, pill, card.clientWidth, card.clientHeight);

    const last = dots.length - 1;
    dots.forEach((dot, i) => {
      const shrinking = (elapsed - FALL_TIME - (last > 0 ? (i / last) * 0.35 : 0)) / 0.18;
      place(dot, radius, Math.min(1, Math.max(0, 1 - shrinking)));
    });

    if (elapsed < FALL_TIME + 0.6) requestAnimationFrame(step);
    else layer.remove();
  }

  requestAnimationFrame(step);
}

function advanceDots(
  dots: Dot[],
  dt: number,
  radius: number,
  pill: { left: number; right: number; y: number; half: number },
  width: number,
  height: number,
) {
  for (const dot of dots) {
    dot.vy += GRAVITY * dt;
    dot.x += dot.vx * dt;
    dot.y += dot.vy * dt;

    // The button is a pill: push the dot out along the line from its nearest inner point.
    const nearestX = Math.min(Math.max(dot.x, pill.left + pill.half), pill.right - pill.half);
    const dx = dot.x - nearestX;
    const dy = dot.y - pill.y;
    const distance = Math.hypot(dx, dy) || 1;
    if (distance < pill.half + radius) {
      const nx = dx / distance;
      const ny = dy / distance;
      dot.x = nearestX + nx * (pill.half + radius);
      dot.y = pill.y + ny * (pill.half + radius);
      const into = dot.vx * nx + dot.vy * ny;
      if (into < 0) {
        dot.vx -= (1 + BOUNCE) * into * nx;
        dot.vy -= (1 + BOUNCE) * into * ny;
      }
      if (ny < 0) dot.vx += ROLL * dt;
    }

    if (dot.x > width - radius) {
      dot.x = width - radius;
      dot.vx = -Math.abs(dot.vx) * 0.5;
    } else if (dot.x < radius) {
      dot.x = radius;
      dot.vx = Math.abs(dot.vx) * 0.5;
    }
    if (dot.y > height - radius) {
      dot.y = height - radius;
      dot.vy = -Math.abs(dot.vy) * BOUNCE;
      // Off the button they turn back along the floor and slow down.
      dot.vx -= ROLL * 0.6 * dt;
      dot.vx *= 1 - 1.5 * dt;
    }
  }

  // Dots push each other apart instead of overlapping.
  for (let i = 0; i < dots.length; i++) {
    for (let j = i + 1; j < dots.length; j++) {
      const [a, b] = [dots[i], dots[j]];
      const dx = b.x - a.x;
      const dy = b.y - a.y;
      const distance = Math.hypot(dx, dy) || 0.01;
      if (distance >= radius * 2) continue;
      const push = (radius * 2 - distance) / 2;
      a.x -= (dx / distance) * push;
      a.y -= (dy / distance) * push;
      b.x += (dx / distance) * push;
      b.y += (dy / distance) * push;
      [a.vx, b.vx] = [b.vx, a.vx];
    }
  }
}

/** To the middle of the field, where the check mark then opens (globals.css, .login-check). */
export function gatherDots(card: HTMLElement, input: HTMLInputElement) {
  const { layer, dots, radius } = liftDots(card, input);
  const origin = card.getBoundingClientRect();
  const field = input.getBoundingClientRect();
  const middle = {
    x: field.left - origin.left - card.clientLeft + field.width / 2,
    y: field.top - origin.top - card.clientTop + field.height / 2,
  };

  const gathered = dots.map(
    (dot) =>
      dot.element.animate([{ transform: at(dot, radius) }, { transform: at(middle, radius) }], {
        duration: 280,
        easing: 'cubic-bezier(0.65, 0, 0.35, 1)',
        fill: 'forwards',
      }).finished,
  );
  Promise.allSettled(gathered).then(() => layer.remove());
}
