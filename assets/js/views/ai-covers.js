// The app's cover dialog (CoverGenerationDialog) with an OpenAI API key:
// find covers already published for the book, or draw two new ones in
// different styles. Found covers are downloaded and checked by this server
// one at a time; each new cover is one request, so both arrive as they are
// ready. Using one replaces the book's cover right away, as in the app.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api, apiUrl } from '../api.js';
import { t } from '../i18n.js';
import { Dialog } from './common.js';
import { AiError, AiWorking, PromptEditor, SourceSwitch } from './ai.js';
import { SupportDialog } from './support.js';

// Option A and B take turns between two pairs of styles, so "Generate new ones" looks different.
const STYLES = [['ai.styleA', 'ai.styleB'], ['ai.styleAAlt', 'ai.styleBAlt']];
let round = 0;
let coverPrompt = null;

function CoverOption({ bookId, label, note, candidate, selected, onSelect }) {
  return html`
    <button type="button" class=${`cover-option ${selected ? 'selected' : ''}`} aria-pressed=${selected}
      disabled=${!candidate} onClick=${onSelect}>
      <span class="cover-option-frame">
        ${candidate
          ? html`<img src=${apiUrl('ai/candidate', { book: bookId, id: candidate.id })} alt=${label} />`
          : html`<span class="cover-option-empty"><strong>${label}</strong><span>${note}</span></span>`}
        ${selected && html`<span class="cover-option-badge">${t('ai.optionSelected')}</span>`}
      </span>
      <span class="cover-option-label">${label}</span>
      ${note && html`<span class="cover-option-note">${note}</span>`}
    </button>`;
}

export function AiCoverDialog({ bookId, draft, onUsed, onClose }) {
  const [mode, setMode] = useState('generate');
  const [support, setSupport] = useState(false);
  const [prompt, setPrompt] = useState(() => coverPrompt ?? t('ai.coverDefaultPrompt'));
  const [editing, setEditing] = useState(false);
  const [reference, setReference] = useState(null);
  const [options, setOptions] = useState([]);
  const [found, setFound] = useState(null);
  const [selected, setSelected] = useState({ generate: null, find: null });
  const [busy, setBusy] = useState(null);
  const [checking, setChecking] = useState(null);
  const [error, setError] = useState(null);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);

  useEffect(() => {
    api('ai/reference', { id: bookId, seriesName: draft.seriesName })
      .then((result) => { if (alive.current) setReference(result.reference); }, () => {});
  }, []);

  const choose = (which, id) => setSelected((current) => ({ ...current, [which]: id }));

  async function generate() {
    const styles = STYLES[round % 2].map((key) => t(key));
    round += 1;
    const pending = [{ key: 'a', label: t('ai.optionA'), style: styles[0] }, { key: 'b', label: t('ai.optionB'), style: styles[1] }];
    setOptions(pending.map((option) => ({ ...option, state: 'running', candidate: null })));
    choose('generate', null);
    setError(null);
    setBusy('generate');
    const update = (key, change) => setOptions((current) => current.map((option) => (option.key === key ? { ...option, ...change } : option)));
    await Promise.all(pending.map(async (option) => {
      try {
        const { candidate } = await api('ai/generate-cover', { id: bookId, metadata: draft, prompt, style: option.style });
        if (!alive.current) return;
        update(option.key, { state: 'done', candidate });
        setSelected((current) => (current.generate ? current : { ...current, generate: candidate.id }));
      } catch (failure) {
        if (!alive.current) return;
        update(option.key, { state: 'failed' });
        setError(failure);
      }
    }));
    if (alive.current) setBusy(null);
  }

  async function find() {
    setBusy('find');
    setError(null);
    setFound(null);
    choose('find', null);
    const kept = [];
    try {
      const addresses = (await api('ai/find-covers', { id: bookId, metadata: draft })).found;
      const seen = new Set();
      for (let index = 0; index < addresses.length && alive.current; index += 1) {
        setChecking({ done: index + 1, total: addresses.length });
        let candidate = null;
        try {
          ({ candidate } = await api('ai/fetch-cover', { id: bookId, imageUrl: addresses[index].imageUrl }));
        } catch (failure) {
          // One address that cannot be read is skipped; being signed out ends the search.
          if (failure.code === 'not_signed_in') throw failure;
        }
        if (candidate && !seen.has(candidate.digest)) {
          seen.add(candidate.digest);
          kept.push({ ...candidate, label: addresses[index].label });
          if (alive.current) {
            setFound([...kept]);
            setSelected((current) => (current.find ? current : { ...current, find: candidate.id }));
          }
        }
      }
    } catch (failure) {
      if (alive.current) setError(failure);
    }
    if (!alive.current) return;
    setFound([...kept]);
    setChecking(null);
    setBusy(null);
  }

  async function use() {
    const candidate = selected[mode];
    setBusy('use');
    setError(null);
    try {
      const { book } = await api('ai/use-cover', { id: bookId, candidate });
      onUsed(book);
      onClose();
    } catch (failure) {
      if (!alive.current) return;
      setError(failure);
      setBusy(null);
    }
  }

  const changePrompt = (value) => {
    coverPrompt = value;
    setPrompt(value);
  };
  const working = busy !== null;
  const shownOptions = options.length ? options : [
    { key: 'a', label: t('ai.optionA'), state: 'pending' },
    { key: 'b', label: t('ai.optionB'), state: 'pending' },
  ];
  const optionNote = (option) => (option.state === 'pending' ? t('ai.optionPending')
    : option.state === 'running' ? t('ai.optionGenerating') : option.style);

  return html`
    <${Dialog} title=${mode === 'find' ? t('ai.findTitle') : t('ai.coverTitle')} onClose=${onClose} className="wide ai-cover-dialog">
      <div class="ai-cover-head">
        <${SourceSwitch} value=${mode} disabled=${working} onChange=${setMode} options=${[
          { value: 'find', label: t('ai.modeFind') },
          { value: 'generate', label: t('ai.modeGenerate') },
        ]} />
        <span class="ai-ratio">${t('ai.aspectRatio')}</span>
      </div>

      ${busy === 'generate' && html`<${AiWorking} label=${t('ai.progressCovers')} />`}
      ${busy === 'find' && html`
        <${AiWorking} label=${checking ? t('ai.checkingCovers', { done: checking.done, total: checking.total }) : t('ai.progressFinding')} />`}

      <p class="small muted">${t('ai.disclosure')}</p>
      ${mode === 'find'
        ? html`<p class="muted">${t('ai.findDescription')}</p>`
        : html`
          <p><button type="button" class="link-button" onClick=${() => setSupport(true)}>${t('support.title')}</button></p>
          <${PromptEditor} id=${`${bookId}-cover-prompt`} label=${t('ai.coverPromptLabel')} value=${prompt} onChange=${changePrompt}
            open=${editing} onToggle=${() => setEditing(!editing)} disabled=${working} />
          ${reference && html`<p class="small muted">${t('ai.seriesReference', { title: reference.title })}</p>`}`}

      ${error && html`<${AiError} error=${error} />`}

      ${mode === 'generate' && html`
        <div class="cover-options two">
          ${shownOptions.map((option) => html`
            <${CoverOption} key=${option.key} bookId=${bookId} label=${option.label} note=${optionNote(option)} candidate=${option.candidate}
              selected=${Boolean(option.candidate) && selected.generate === option.candidate.id}
              onSelect=${() => choose('generate', option.candidate.id)} />`)}
        </div>`}
      ${mode === 'find' && found !== null && found.length === 0 && busy !== 'find' && html`<p class="muted">${t('ai.findEmpty')}</p>`}
      ${mode === 'find' && found && found.length > 0 && html`
        <div class="cover-options">
          ${found.map((candidate) => html`
            <${CoverOption} key=${candidate.id} bookId=${bookId} label=${candidate.label}
              note=${t('lookup.coverResolution', { width: candidate.width, height: candidate.height })} candidate=${candidate}
              selected=${selected.find === candidate.id} onSelect=${() => choose('find', candidate.id)} />`)}
        </div>`}

      <div class="actions">
        ${mode === 'find'
          ? html`
            <button type="button" class="button" disabled=${working} onClick=${find}>
              <span class="icon icon-auto-awesome" aria-hidden="true"></span>
              ${busy === 'find' ? t('ai.finding') : found && found.length ? t('ai.findAgain') : t('ai.find')}
            </button>`
          : html`
            <button type="button" class="button" disabled=${working || prompt.trim() === ''} onClick=${generate}>
              <span class="icon icon-auto-awesome" aria-hidden="true"></span>
              ${busy === 'generate' ? t('ai.generating') : options.length ? t('ai.regenerate') : t('ai.generate')}
            </button>`}
        <button type="button" class="button primary" disabled=${working || !selected[mode]} onClick=${use}>
          ${busy === 'use' ? t('status.saving') : t('ai.useCover')}
        </button>
      </div>
      ${support && html`<${SupportDialog} onClose=${() => setSupport(false)} />`}
    <//>`;
}
