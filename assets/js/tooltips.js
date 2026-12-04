// Tooltips: the name of a button that shows only an icon, or a few words on
// a choice. An element with data-tip shows it (and data-tip-title above it,
// stronger). None shows at once, which would only get in the way: it waits
// a little under the pointer, or on the focus the keyboard brings, and on a
// touch screen it comes with a long press. Once one is in sight, moving on
// to the next shows that one without the wait again.

const WAIT = 500;
// Within this time after one was put away, the next one shows straight away.
const WARM = 300;
const PRESS = 450;
// A finger that moves further than this is scrolling, not pressing.
const SLOP = 10;
// How long a tip a long press showed stays after the finger is lifted.
const LINGER = 1500;

let tip = null;
let shownFor = null;
let lastHidden = 0;
let waiting = 0;
let pressing = null;
let lingering = 0;
let swallowClick = false;

const tipped = (target) => (target instanceof Element ? target.closest('[data-tip]') : null);

function hide() {
  clearTimeout(waiting);
  clearTimeout(lingering);
  waiting = 0;
  if (!tip) return;
  tip.remove();
  tip = null;
  shownFor = null;
  lastHidden = performance.now();
}

/** Puts the tip above the element, or below it when there is no room above, inside the screen. */
function place(element) {
  const box = element.getBoundingClientRect();
  const own = tip.getBoundingClientRect();
  const room = document.documentElement.clientWidth;
  let left = Math.max(8, Math.min(room - own.width - 8, box.left + box.width / 2 - own.width / 2));
  const above = box.top - own.height - 8;
  let top = above >= 8 ? above : box.bottom + 8;
  tip.classList.toggle('below', above < 8);
  tip.style.left = `${left}px`;
  tip.style.top = `${top}px`;
  // Inside a dialog that moves (a sheet being pulled), fixed is from the dialog: corrected by what it moved.
  const now = tip.getBoundingClientRect();
  left += left - now.left;
  top += top - now.top;
  tip.style.left = `${left}px`;
  tip.style.top = `${top}px`;
}

function show(element) {
  if (!element.isConnected || !element.dataset.tip) return;
  hide();
  tip = document.createElement('div');
  tip.className = 'tooltip';
  tip.setAttribute('role', 'tooltip');
  if (element.dataset.tipTitle) {
    const title = document.createElement('strong');
    title.textContent = element.dataset.tipTitle;
    tip.append(title);
  }
  const text = document.createElement('span');
  text.textContent = element.dataset.tip;
  tip.append(text);
  // A modal dialog is above everything else on the page: the tip goes inside the one open.
  const dialogs = [...document.querySelectorAll('dialog[open]')];
  (element.closest('dialog[open]') || dialogs[dialogs.length - 1] || document.body).append(tip);
  shownFor = element;
  place(element);
  const watch = () => {
    if (!tip || shownFor !== element) return;
    if (!element.isConnected) hide();
    else requestAnimationFrame(watch);
  };
  requestAnimationFrame(watch);
}

/** Shows the element's tip after the wait, or at once while another one is (or was just) in sight. */
function soon(element) {
  clearTimeout(waiting);
  if (shownFor === element) return;
  if (tip || performance.now() - lastHidden < WARM) {
    show(element);
    return;
  }
  waiting = setTimeout(() => show(element), WAIT);
}

export function installTooltips() {
  document.addEventListener('pointerover', (event) => {
    if (event.pointerType === 'touch') return;
    const element = tipped(event.target);
    if (element) soon(element);
  }, true);
  document.addEventListener('pointerout', (event) => {
    if (event.pointerType === 'touch') return;
    const element = tipped(event.target);
    if (!element || element.contains(event.relatedTarget)) return;
    if (shownFor === element) hide();
    else if (!shownFor) clearTimeout(waiting);
  }, true);
  // Only a focus moved by the keyboard shows the tip: not the one a closed dialog gives back to its button.
  let tabbing = false;
  document.addEventListener('focusin', (event) => {
    const element = tipped(event.target);
    // A radio inside a choice's label has the focus, and the label the tip.
    if (element && tabbing && event.target.matches(':focus-visible')) soon(element);
  });
  document.addEventListener('focusout', (event) => {
    if (tipped(event.target) === shownFor || !shownFor) hide();
  });

  document.addEventListener('pointerdown', (event) => {
    tabbing = false;
    if (event.pointerType !== 'touch') {
      hide();
      return;
    }
    const element = tipped(event.target);
    hide();
    swallowClick = false;
    if (!element) return;
    pressing = { element, x: event.clientX, y: event.clientY, timer: setTimeout(() => {
      show(element);
      swallowClick = true;
      pressing = null;
    }, PRESS) };
  }, true);
  document.addEventListener('pointermove', (event) => {
    if (pressing && Math.hypot(event.clientX - pressing.x, event.clientY - pressing.y) > SLOP) {
      clearTimeout(pressing.timer);
      pressing = null;
    }
  }, true);
  const release = () => {
    if (pressing) {
      clearTimeout(pressing.timer);
      pressing = null;
    }
    if (tip && swallowClick) lingering = setTimeout(hide, LINGER);
  };
  document.addEventListener('pointerup', release, true);
  document.addEventListener('pointercancel', release, true);
  // The long press only showed the tip: it neither opens the menu of the page nor presses the button.
  document.addEventListener('contextmenu', (event) => {
    if (swallowClick || pressing) event.preventDefault();
  }, true);
  document.addEventListener('click', (event) => {
    if (!swallowClick) return;
    swallowClick = false;
    event.preventDefault();
    event.stopPropagation();
  }, true);

  document.addEventListener('keydown', (event) => {
    tabbing = event.key === 'Tab' || event.key.startsWith('Arrow');
    if (event.key === 'Escape' && tip) hide();
  }, true);
  document.addEventListener('scroll', hide, true);
  window.addEventListener('resize', hide);
  window.addEventListener('blur', hide);
}
