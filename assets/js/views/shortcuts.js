// The list of keyboard shortcuts, opened with "?" on any screen (keys.js
// says when a key may act). Nothing on the screens points to it: it is there
// for whoever looks for it, as on most sites.

import { html, useEffect, useState } from '../lib.js';
import { t } from '../i18n.js';
import { Dialog } from './common.js';
import { shortcut } from '../keys.js';

// A Mac's keyboard says ⌘ where others say Ctrl.
const MAC = /Mac|iPhone|iPad/.test(navigator.platform || '');

function groups() {
  const ctrl = MAC ? '⌘' : t('shortcuts.ctrl');
  return [
    [t('nav.library'), [
      [['←', '→', '↑', '↓'], t('shortcuts.covers')],
      [['Enter'], t('shortcuts.openBook')],
      [['/'], t('shortcuts.search')],
      [[ctrl, 'A'], t('shortcuts.selectShown'), true],
      [['Esc'], t('shortcuts.leave')],
    ]],
    [t('shortcuts.book'), [
      [['←', '→'], t('shortcuts.otherBook')],
      [['Enter'], t('reader.read')],
      [['1', '5'], t('shortcuts.rate'), 'range'],
      [['0'], t('rating.clear')],
      [[ctrl, 'S'], t('action.save'), true],
      [['Esc'], t('shortcuts.backToLibrary')],
    ]],
    [t('reader.title'), [
      [['←', '→'], t('shortcuts.turnPage')],
      [[t('shortcuts.space')], t('shortcuts.nextPage')],
      [['F'], t('shortcuts.bars')],
      [['/'], t('shortcuts.searchBook')],
      [['Esc'], t('shortcuts.back')],
    ]],
  ];
}

export function ShortcutsDialog({ onClose }) {
  return html`
    <${Dialog} title=${t('shortcuts.title')} onClose=${onClose} className="shortcuts">
      <div class="shortcut-groups">
        ${groups().map(([name, rows]) => html`
          <section class="shortcut-group" key=${name}>
            <h3>${name}</h3>
            <dl>
              ${rows.map(([keys, label, together]) => html`
                <div class="shortcut-row">
                  <dt>${keys.map((key, index) => html`
                    ${index > 0 && together && html`<span class="shortcut-plus" aria-hidden="true">${together === 'range' ? '–' : '+'}</span>`}<kbd>${key}</kbd>`)}</dt>
                  <dd>${label}</dd>
                </div>`)}
            </dl>
          </section>`)}
      </div>
    <//>`;
}

/**
 * The list, opened by "?": [the dialog or null, a function that opens it].
 * With listen false the screen passes "?" on itself (the reader, whose book
 * is in a frame of its own).
 */
export function useShortcutsList({ listen = true } = {}) {
  const [open, setOpen] = useState(false);
  useEffect(() => {
    if (!listen) return undefined;
    const key = (event) => {
      if (event.key !== '?' || !shortcut(event)) return;
      event.preventDefault();
      setOpen(true);
    };
    window.addEventListener('keydown', key);
    return () => window.removeEventListener('keydown', key);
  }, [listen]);
  return [open ? html`<${ShortcutsDialog} onClose=${() => setOpen(false)} />` : null, () => setOpen(true)];
}
