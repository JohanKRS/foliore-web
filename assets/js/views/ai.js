// The AI features with the person's own OpenAI, Anthropic or Google Gemini API
// key (the app's OpenAiApiService): the keys in Settings, and the pieces the metadata dialog
// (ai-metadata.js) and the cover dialog share. Nothing changes in a book
// until the person applies a preview (and saves) or uses a cover.

import { html, useEffect, useLayoutEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import { languageName } from '../languages.js';
import { coverUrl, displayDescription, formatSeriesIndex, placeholderTone } from '../format.js';
import { ChoiceGroup, Dialog, Notice, PasswordField, Progress } from './common.js';

let known = null;
let asking = null;
let generation = 0;
// The screens shown now that follow the answer: a key saved or cleared in Settings shows or hides the AI at once.
const watchers = new Set();

function publishStatus(next) {
  known = next;
  watchers.forEach((watch) => watch(next));
}

/** Forgets the answer and cached AI form picks, for the next account to sign in on this page. */
export function resetAiStatus() {
  known = null;
  asking = null;
  generation += 1;
  metadataNotes = '';
  keptPicks.clear();
}

/**
 * Whether this account has an API key ({ hasApiKey }: OpenAI's,
 * Anthropic's or Google's; hasOpenAiKey, hasAnthropicKey and hasGeminiKey
 * say which, and canDraw whether one draws covers), or null until the
 * server answered. Asked once per visit: Settings › AI updates it, and every
 * screen that follows it, when a key changes here.
 */
export function useAiStatus() {
  const [status, setStatus] = useState(known);
  useEffect(() => {
    watchers.add(setStatus);
    if (known) {
      setStatus(known);
      return () => watchers.delete(setStatus);
    }
    let alive = true;
    const mine = generation;
    asking ??= api('ai').then((result) => {
      if (mine === generation) publishStatus(result.ai);
      return result.ai;
    }).finally(() => { if (mine === generation) asking = null; });
    asking.then((ai) => { if (alive) setStatus(ai); }, () => {});
    return () => {
      alive = false;
      watchers.delete(setStatus);
    };
  }, []);
  return status;
}

/** Where each provider's keys are made, linked in its dialog. */
const KEY_PAGES = {
  openai: 'https://platform.openai.com/api-keys',
  anthropic: 'https://platform.claude.com/settings/keys',
  gemini: 'https://aistudio.google.com/apikey',
};
// The keys, in the order of the list: the provider's name, whether the status has its key, and the dialog's words.
const KEYS = [
  { provider: 'openai', name: 'OpenAI', saved: 'hasOpenAiKey', heading: 'ai.keyHeading', link: 'ai.keyLink' },
  { provider: 'anthropic', name: 'Anthropic', saved: 'hasAnthropicKey', heading: 'ai.anthropicKeyHeading', link: 'ai.anthropicKeyLink' },
  { provider: 'gemini', name: 'Google Gemini', saved: 'hasGeminiKey', heading: 'ai.geminiKeyHeading', link: 'ai.geminiKeyLink' },
];

/** The AI part of Settings: the API keys (OpenAI, Anthropic, Google Gemini), kept sealed on this server, and the models of each use. */
export function AiSection() {
  const [status, setStatus] = useState(null);
  const [error, setError] = useState(null);
  const [notice, setNotice] = useState(null);
  const [info, setInfo] = useState(false);
  const [editing, setEditing] = useState(null);

  function remember(next) {
    publishStatus(next);
    setStatus(next);
  }

  useEffect(() => {
    api('ai').then((result) => remember(result.ai), setError);
  }, []);

  async function chooseTextLanguage(value) {
    setError(null);
    setNotice(null);
    remember({ ...status, textLanguage: value });
    try {
      remember((await api('ai/text-language', { value })).ai);
    } catch (failure) {
      setError(failure);
    }
  }

  // The section's "i": on a phone the section's title is the page's, so it goes beside the keys' title.
  const infoButton = (where) => html`
    <button type="button" class=${`title-info ${where}`} aria-expanded=${info} aria-label=${t('ai.about')} title=${t('ai.about')}
      onClick=${() => setInfo(!info)}>
      <span class="icon icon-info" aria-hidden="true"></span>
    </button>`;
  const editingKey = KEYS.find((key) => key.provider === editing);
  return html`
    <section class="settings-section ai-settings" id="ai-settings">
      <h2 class="section-title with-info">
        <span>${t('ai.title')}</span>
        ${infoButton('ai-info-title')}
      </h2>
      ${info && html`<p class="small muted ai-intro">${t('ai.intro')}</p>`}
      ${status
        ? html`
          <div class="kindle-group ai-keys-group">
            <h3 class="group-title with-info"><span>${t('ai.keysHeading')}</span>${infoButton('ai-info-keys')}</h3>
            <ul class="ai-keys">
              ${KEYS.map((key) => html`
                <li key=${key.provider} class="ai-key">
                  <span class="ai-key-name">${key.name}</span>
                  <span class=${`ai-key-state ${status[key.saved] ? 'ready' : ''}`}>${t(status[key.saved] ? 'ai.keySavedShort' : 'ai.keyNone')}</span>
                  <button type="button" class=${`button ${status[key.saved] ? '' : 'primary'}`}
                    aria-label=${`${t(status[key.saved] ? 'ai.keyChange' : 'ai.keyAdd')}: ${key.name}`}
                    onClick=${() => { setNotice(null); setError(null); setEditing(key.provider); }}>
                    ${t(status[key.saved] ? 'ai.keyChange' : 'ai.keyAdd')}
                  </button>
                </li>`)}
            </ul>
          </div>
          ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
          ${notice && html`<${Notice} tone="success">${notice}<//>`}
          ${status.hasApiKey && html`<${AiModelSettings} key=${`${status.hasOpenAiKey}${status.hasAnthropicKey}${status.hasGeminiKey}`} status=${status}
            onStatus=${remember} onTextLanguage=${chooseTextLanguage} />`}`
        : html`
          ${!error && html`<p class="muted">${t('status.loading')}</p>`}
          ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}`}
      ${editingKey && html`<${AiKeyDialog} keyInfo=${editingKey} saved=${status[editingKey.saved]} onClose=${() => setEditing(null)}
        onDone=${(next, message) => { remember(next); setNotice(message); setEditing(null); }} />`}
    </section>`;
}

/** One provider's API key, in a small dialog (a sheet on a phone): a field for the key, where to make one, and Remove when one is saved. */
function AiKeyDialog({ keyInfo, saved, onClose, onDone }) {
  const [key, setKey] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const { provider } = keyInfo;

  async function run(route, body, message) {
    setBusy(true);
    setError(null);
    try {
      onDone((await api(route, body)).ai, message);
    } catch (failure) {
      setError(failure);
      setBusy(false);
    }
  }

  const save = (event) => {
    event.preventDefault();
    if (key.trim() !== '') run('ai/key', { apiKey: key, provider }, t('ai.keySaved'));
  };
  return html`
    <${Dialog} title=${t(keyInfo.heading)} onClose=${busy ? () => {} : onClose} className="small ai-key-dialog">
      <form onSubmit=${save}>
        <${PasswordField} id=${`${provider}-key`} label=${t('ai.keyField')} value=${key} onInput=${setKey} autofocus
          autocomplete="off" required=${false} maxLength=${1024} hint=${t('ai.keyHint')} />
        <p class="hint ai-key-link">
          <a href=${KEY_PAGES[provider]} target="_blank" rel="noopener noreferrer">${t(keyInfo.link)}</a>
        </p>
        ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
        <div class="actions ai-key-actions">
          ${saved && html`<button type="button" class="button quiet danger-text" disabled=${busy}
            onClick=${() => run('ai/key-clear', { provider }, t('ai.keyCleared'))}>${t('ai.keyClear')}</button>`}
          <span class="spacer"></span>
          <button type="button" class="button" disabled=${busy} onClick=${onClose}>${t('action.cancel')}</button>
          <button type="submit" class="button primary" disabled=${busy || key.trim() === ''}>${t('action.save')}</button>
        </div>
      </form>
    <//>`;
}

const EFFORTS = [['low', 'ai.effortLow'], ['medium', 'ai.effortMedium'], ['high', 'ai.effortHigh']];
const QUALITIES = [['auto', 'ai.qualityAuto'], ['low', 'ai.qualityLow'], ['medium', 'ai.qualityMedium'], ['high', 'ai.qualityHigh']];
const effortLabel = (value) => t((EFFORTS.find(([key]) => key === value) || EFFORTS[1])[1]);

/** A model to choose: "The newest" (the default), then each model the key lists. */
function ModelSelect({ id, label, value, models, newest, onChange, disabled }) {
  const ids = models.map((model) => model.id);
  if (value && !ids.includes(value)) ids.unshift(value);
  return html`
    <div class="field">
      <label for=${id}>${label}</label>
      <select id=${id} value=${value || ''} disabled=${disabled} onChange=${(event) => onChange(event.currentTarget.value)}>
        <option value="">${newest ? t('ai.newestModel', { model: newest }) : t('ai.newestModelUnknown')}</option>
        ${ids.map((model) => html`<option value=${model}>${model}</option>`)}
      </select>
    </div>`;
}

// The languages the voice conversation can be set to speak, besides the page's and the book's.
const VOICE_LANGUAGES = ['pt-BR', 'pt-PT', 'en-US', 'en-GB', 'es', 'fr', 'de', 'it', 'nl', 'pl', 'sv', 'da', 'nb', 'fi', 'cs', 'el', 'tr', 'ru', 'uk',
  'ar', 'he', 'hi', 'id', 'vi', 'th', 'ja', 'ko', 'zh-CN'];
const VOICES = ['marin', 'cedar', 'alloy', 'ash', 'ballad', 'coral', 'echo', 'sage', 'shimmer', 'verse'];
// Gemini Live's voices (AiSettings::GEMINI_VOICES).
const GEMINI_VOICES = ['Zephyr', 'Puck', 'Charon', 'Kore', 'Fenrir', 'Leda', 'Orus', 'Aoede', 'Callirrhoe', 'Autonoe', 'Enceladus', 'Iapetus',
  'Umbriel', 'Algieba', 'Despina', 'Erinome', 'Algenib', 'Rasalgethi', 'Laomedeia', 'Achernar', 'Alnilam', 'Schedar', 'Gacrux', 'Pulcherrima',
  'Achird', 'Zubenelgenubi', 'Vindemiatrix', 'Sadachbia', 'Sadaltager', 'Sulafat'];
const voiceName = (voice) => voice.charAt(0).toUpperCase() + voice.slice(1);

/** A text model and its effort, for one use; no effort for a model without one. */
function TextModel({ id, label, model, effort, models, newest, inUse, disabled, onModel, onEffort }) {
  const shown = model || newest || inUse;
  const listed = models?.find((item) => item.id === shown);
  const reasoning = listed ? listed.reasoning : true;
  return html`
    <${ModelSelect} id=${`${id}-model`} label=${label} value=${model} models=${models || []} newest=${newest || inUse}
      disabled=${disabled || !models} onChange=${onModel} />
    <${ChoiceGroup} name=${`${id}-effort`} label=${t('ai.effortLabel')} value=${effort} disabled=${disabled || !reasoning}
      onChange=${onEffort} options=${EFFORTS.map(([value, key]) => ({ value, label: t(key) }))} />
    ${!reasoning && html`<p class="hint">${t('ai.effortNone')}</p>`}`;
}

// Who can write each use's text, and draw the covers: those whose keys are saved.
const PROVIDERS = [['openai', 'ai.providerOpenAi', 'hasOpenAiKey'], ['anthropic', 'ai.providerAnthropic', 'hasAnthropicKey'],
  ['gemini', 'ai.providerGemini', 'hasGeminiKey']];
const providersOf = (status, only) => PROVIDERS.filter(([value, , saved]) => status[saved] && (!only || only.includes(value)));
// A choice among the providers with a key, shown when there are two or more.
function ProviderChoice({ id, label, status, only, value, disabled, onChange }) {
  const options = providersOf(status, only);
  if (options.length < 2) return null;
  return html`
    <${ChoiceGroup} name=${`${id}-provider`} label=${label} value=${value} disabled=${disabled} onChange=${onChange}
      options=${options.map(([choice, key]) => ({ value: choice, label: t(key) }))} />`;
}

// Each use's model field, by provider.
const MODEL_FIELDS = {
  covers: { openai: 'textModel', anthropic: 'claudeCoversModel', gemini: 'geminiCoversModel' },
  metadata: { openai: 'metadataModel', anthropic: 'claudeMetadataModel', gemini: 'geminiMetadataModel' },
  chat: { openai: 'chatModel', gemini: 'geminiChatModel' },
};
// A provider's text models in the list Settings got, and the newest of them.
const textModels = (list, provider) => (provider === 'anthropic' ? list.claude || [] : provider === 'gemini' ? list.gemini?.text || [] : list.text || []);
const newestText = (list, provider) => list?.newest?.[provider === 'anthropic' ? 'claude' : provider === 'gemini' ? 'gemini' : 'text'];

/**
 * The text of one use (the covers' research and prompts, the book's
 * details, or the conversation in the reader): which provider writes it,
 * when two or more keys are saved, and that provider's model and effort.
 * Each provider keeps its own model.
 */
function UseModel({ id, label, providerLabel = t('ai.providerLabel'), use, status, list, disabled, choose }) {
  const only = use === 'chat' ? ['openai', 'gemini'] : null;
  const fallback = providersOf(status, only)[0]?.[0] || 'openai';
  const provider = status[`${use}Provider`] || fallback;
  const field = MODEL_FIELDS[use][provider] || MODEL_FIELDS[use].openai;
  const effortField = use === 'covers' ? 'textEffort' : `${use}Effort`;
  const inUse = status.inUse?.[use === 'covers' ? 'text' : use];
  return html`
    <${ProviderChoice} id=${id} label=${providerLabel} status=${status} only=${only} value=${provider} disabled=${disabled}
      onChange=${(value) => choose({ [`${use}Provider`]: value })} />
    <${TextModel} id=${id} label=${label} model=${status[field]} effort=${status[effortField] || (use === 'chat' ? 'low' : 'medium')}
      models=${list ? textModels(list, provider) : null} newest=${newestText(list, provider)} inUse=${inUse}
      disabled=${disabled} onModel=${(value) => choose({ [field]: value })}
      onEffort=${(value) => choose({ [effortField]: value })} />`;
}

/**
 * The models of each use, from the lists the API keys give: the newest
 * unless one is chosen. The covers' text (OpenAI, Claude or Gemini) and
 * effort, and who draws them (OpenAI or Gemini) with its image model and
 * quality; the book's details', with the language of their tags and
 * About; the conversation in the reader's (OpenAI or Gemini); and the voice
 * conversation's provider, model, language and voice.
 */
function AiModelSettings({ status, onStatus, onTextLanguage }) {
  const [list, setList] = useState(null);
  const [error, setError] = useState(null);
  const [saving, setSaving] = useState(false);
  useEffect(() => {
    let alive = true;
    setError(null);
    api('ai/models').then((result) => {
      if (!alive) return;
      setList(result.models);
      onStatus(result.ai);
    }, (failure) => { if (alive) setError(failure); });
    return () => { alive = false; };
  }, []);

  async function choose(change) {
    setSaving(true);
    setError(null);
    onStatus({ ...status, ...change });
    try {
      onStatus((await api('ai/models', change)).ai);
    } catch (failure) {
      setError(failure);
    } finally {
      setSaving(false);
    }
  }

  const talks = status.hasOpenAiKey || status.hasGeminiKey;
  const drawer = status.imageProvider || (status.hasOpenAiKey ? 'openai' : 'gemini');
  const googleDraws = drawer === 'gemini';
  const voiceProvider = status.voiceProvider || (status.hasOpenAiKey ? 'openai' : 'gemini');
  const googleSpeaks = voiceProvider === 'gemini';
  const voices = list ? (googleSpeaks ? list.gemini?.voice || [] : list.voice || []) : null;
  const page = languageName(language()) || language();
  const languages = VOICE_LANGUAGES.map((code) => [code, languageName(code) || code]).sort((a, b) => a[1].localeCompare(b[1], language()));
  const voiceLanguage = status.voiceLanguage || '';
  if (voiceLanguage && voiceLanguage !== 'book' && !VOICE_LANGUAGES.includes(voiceLanguage)) languages.unshift([voiceLanguage, languageName(voiceLanguage) || voiceLanguage]);
  const failedKey = { openai: 'ai.modelsFailedOpenAi', anthropic: 'ai.modelsFailedAnthropic', gemini: 'ai.modelsFailedGemini' };
  const failed = (list?.failed || []).map((provider) => html`<${Notice} tone="danger">${t(failedKey[provider] || 'ai.modelsFailed')}<//>`);
  return html`
    <div class="ai-models">
      ${!list && !error && html`<p class="hint">${t('ai.modelsLoading')}</p>`}
      ${error && html`<${Notice} tone="danger">${t('ai.modelsFailed')} ${errorText(error)}<//>`}
      ${failed}
      <div class="kindle-group">
        <h3 class="group-title">${t('ai.groupCovers')}</h3>
        <${UseModel} id="ai-text" label=${t('ai.textModel')} providerLabel=${t('ai.textProviderLabel')} use="covers" status=${status} list=${list}
          disabled=${saving} choose=${choose} />
        ${status.hasOpenAiKey || status.hasGeminiKey
          ? html`
            <${ProviderChoice} id="ai-image" label=${t('ai.imageProviderLabel')} status=${status} only=${['openai', 'gemini']} value=${drawer}
              disabled=${saving} onChange=${(value) => choose({ imageProvider: value })} />
            <${ModelSelect} id="ai-image-model" label=${t('ai.imageModel')} value=${status[googleDraws ? 'geminiImageModel' : 'imageModel']}
              models=${(googleDraws ? list?.gemini?.image : list?.image) || []}
              newest=${(googleDraws ? list?.newest?.geminiImage : list?.newest?.image) || (status.inUse?.imageProvider === drawer ? status.inUse?.image : null)}
              disabled=${saving || !list} onChange=${(value) => choose({ [googleDraws ? 'geminiImageModel' : 'imageModel']: value })} />
            <${ChoiceGroup} name="ai-image-quality" label=${t('ai.imageQuality')} value=${status.imageQuality || 'auto'} disabled=${saving}
              onChange=${(value) => choose({ imageQuality: value })} options=${QUALITIES.map(([value, key]) => ({ value, label: t(key) }))} />`
          : html`<p class="kindle-state">${t('ai.imagesNeedOpenAi')}</p>`}
      </div>
      <div class="kindle-group">
        <h3 class="group-title">${t('ai.groupMetadata')}</h3>
        <${UseModel} id="ai-metadata" label=${t('ai.modelLabel')} use="metadata" status=${status} list=${list} disabled=${saving} choose=${choose} />
        <${ChoiceGroup} name="ai-text-language" label=${t('ai.textLanguage')} value=${status.textLanguage || 'book'}
          onChange=${onTextLanguage} disabled=${saving} options=${[
            { value: 'book', label: t('ai.textLanguageBook') },
            { value: 'app', label: t('ai.textLanguageApp') },
          ]} />
      </div>
      ${talks && html`
        <div class="kindle-group">
          <h3 class="group-title">${t('ai.groupChat')}</h3>
          <${UseModel} id="ai-chat" label=${t('ai.modelLabel')} use="chat" status=${status} list=${list} disabled=${saving} choose=${choose} />
        </div>
        <div class="kindle-group">
          <h3 class="group-title">${t('ai.groupVoice')}</h3>
          <${ProviderChoice} id="ai-voice" label=${t('ai.providerLabel')} status=${status} only=${['openai', 'gemini']} value=${voiceProvider}
            disabled=${saving} onChange=${(value) => choose({ voiceProvider: value })} />
          <${ModelSelect} id="ai-voice-model" label=${t('ai.modelLabel')} value=${status[googleSpeaks ? 'geminiVoiceModel' : 'voiceModel']} models=${voices || []}
            newest=${(googleSpeaks ? list?.newest?.geminiVoice : list?.newest?.voice) || (status.inUse?.voiceProvider === voiceProvider ? status.inUse?.voice : null)}
            disabled=${saving || !list} onChange=${(value) => choose({ [googleSpeaks ? 'geminiVoiceModel' : 'voiceModel']: value })} />
          ${voices && !voices.length && html`<p class="hint">${t('ai.voiceNone')}</p>`}
          <div class="field">
            <label for="ai-voice-language">${t('ai.voiceLanguage')}</label>
            <select id="ai-voice-language" value=${voiceLanguage} disabled=${saving} onChange=${(event) => choose({ voiceLanguage: event.currentTarget.value })}>
              <option value="">${t('ai.voiceLanguagePage', { language: page })}</option>
              <option value="book">${t('ai.voiceLanguageBook')}</option>
              ${languages.map(([code, name]) => html`<option value=${code}>${name}</option>`)}
            </select>
          </div>
          <${VoicePicker} key=${voiceProvider} provider=${voiceProvider} value=${googleSpeaks ? status.geminiVoice || GEMINI_VOICES[0] : status.voice || 'marin'}
            language=${voiceLanguage} disabled=${saving} onChange=${(value) => choose({ [googleSpeaks ? 'geminiVoice' : 'voice']: value })} />
        </div>`}
    </div>`;
}

/**
 * The voices to choose from, each with a short sample in the language
 * chosen, said by the voice conversation's model: OpenAI's voices, or
 * Gemini's.
 */
function VoicePicker({ provider, value, language: spoken, disabled, onChange }) {
  const [playing, setPlaying] = useState(null);
  const [failed, setFailed] = useState(null);
  const sample = useRef(null);
  const playToken = useRef(0);
  const google = provider === 'gemini';
  useEffect(() => () => {
    playToken.current += 1;
    sample.current?.stop();
  }, []);
  function play(voice) {
    playToken.current += 1;
    const token = playToken.current;
    sample.current?.stop();
    sample.current = null;
    if (playing === voice) {
      setPlaying(null);
      return;
    }
    setFailed(null);
    setPlaying(voice);
    import(google ? '../reader/gemini-voice.js' : '../reader/voice-call.js').then(({ playSample }) => {
      if (playToken.current !== token) return;
      const now = playSample(voice, spoken === 'book' || !spoken ? language() : spoken);
      sample.current = now;
      now.done.then(() => {
        setPlaying((current) => (current === voice && sample.current === now ? null : current));
      }, () => {
        if (sample.current !== now) return;
        setFailed(voice);
        setPlaying((current) => (current === voice ? null : current));
      });
    }, () => {
      if (playToken.current !== token) return;
      setFailed(voice);
      setPlaying((current) => (current === voice ? null : current));
    });
  }
  return html`
    <div class="field">
      <span class="field-label" id="ai-voice-label">${t('ai.voiceLabel')}</span>
      <div class="voice-choices" role="radiogroup" aria-labelledby="ai-voice-label">
        ${(google ? GEMINI_VOICES : VOICES).map((voice) => html`
          <div key=${voice} class=${`voice-choice ${value === voice ? 'selected' : ''}`}>
            <button type="button" role="radio" aria-checked=${value === voice} class="voice-name" disabled=${disabled} onClick=${() => onChange(voice)}>
              ${voiceName(voice)}
            </button>
            <button type="button" class="icon-button" aria-label=${t(playing === voice ? 'ai.voiceStop' : 'ai.voicePlay', { voice: voiceName(voice) })}
              title=${failed === voice ? t('ai.voiceSampleFailed') : null} onClick=${() => play(voice)}>
              <span class=${`icon ${playing === voice ? 'icon-stop' : failed === voice ? 'icon-info' : 'icon-play'}`} aria-hidden="true"></span>
            </button>
          </div>`)}
      </div>
    </div>`;
}

/** The time a request has been running, as m:ss, since an answer checked on the web can take a minute. */
function useElapsed() {
  const [seconds, setSeconds] = useState(0);
  useEffect(() => {
    const started = Date.now();
    const timer = setInterval(() => setSeconds(Math.floor((Date.now() - started) / 1000)), 1000);
    return () => clearInterval(timer);
  }, []);
  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

/** AiGeneratingStatus: what is running, and for how long. */
export function AiWorking({ label }) {
  const elapsed = useElapsed();
  return html`
    <div class="ai-working">
      <p class="ai-working-line"><span>${label}</span><span class="ai-elapsed">${elapsed}</span></p>
      <${Progress} label=${label} />
    </div>`;
}

/** AiErrorMessage: why a request failed, with OpenAI's own words when the reason is not a known one. */
export function AiError({ error }) {
  const detail = error.code === 'ai_request_failed' && typeof error.details?.detail === 'string' ? error.details.detail.trim() : '';
  return html`
    <${Notice} tone="danger">
      <p>${errorText(error.code === 'ai_request_failed' ? { code: error.code } : error)}</p>
      ${detail && html`<p class="small server-reply">${detail}</p>`}
    <//>`;
}

// Each provider's name, as the notices name who gets what.
const PROVIDER_NAMES = { openai: 'OpenAI', anthropic: 'Anthropic', gemini: 'Google' };
const WRITER_NAMES = { openai: 'OpenAI', anthropic: 'Claude', gemini: 'Gemini' };

/** What the "i" of a request says: whose key it uses, and what goes where (the covers' text and drawing can go to two). */
function dataWords(writer, drawer) {
  const one = { openai: ['ai.usingApiKey', 'ai.disclosure'], anthropic: ['ai.usingAnthropicKey', 'ai.disclosureClaude'], gemini: ['ai.usingGeminiKey', 'ai.disclosureGemini'] };
  if (!drawer || drawer === writer) {
    const [heading, disclosure] = one[writer] || one.openai;
    return { heading: t(heading), disclosure: t(disclosure) };
  }
  if (writer === 'anthropic' && drawer === 'openai') return { heading: t('ai.usingApiKeys'), disclosure: t('ai.disclosureClaudeCovers') };
  const providers = new Intl.ListFormat(language(), { type: 'conjunction' }).format([PROVIDER_NAMES[writer], PROVIDER_NAMES[drawer]]);
  return {
    heading: t('ai.usingKeysOf', { providers }),
    disclosure: t('ai.disclosureCoversTwo', { writer: WRITER_NAMES[writer], drawer: WRITER_NAMES[drawer] }),
  };
}

/** AiDataNoticeToggle: which account pays, and what is sent, one tap away. */
/** What a request sends, and the model it goes to ('text' or 'image') as Settings left it. */
export function AiDataNotice({ kind = 'text', compact = false }) {
  const [open, setOpen] = useState(false);
  const box = useRef(null);
  // The "i" alone (compact), on the line of a dialog's buttons: what it says opens over that line, and goes on a tap elsewhere.
  useEffect(() => {
    if (!compact || !open) return undefined;
    const away = (event) => {
      if (box.current && !box.current.contains(event.target)) setOpen(false);
    };
    document.addEventListener('pointerdown', away);
    return () => document.removeEventListener('pointerdown', away);
  }, [compact, open]);
  const status = useAiStatus();
  // The book's details ('text') have their own text model; finding covers ('find') and drawing them use the covers'.
  const details = kind === 'text';
  const textModel = details ? status?.inUse?.metadata : status?.inUse?.text;
  // Who writes the text (OpenAI, Claude or Gemini, as chosen) and who draws the covers (OpenAI or Gemini).
  const writer = (details ? status?.inUse?.metadataProvider : status?.inUse?.textProvider) || 'openai';
  const drawer = status?.inUse?.imageProvider || 'openai';
  const imageModel = status?.[drawer === 'gemini' ? 'geminiImageModel' : 'imageModel'] || status?.inUse?.image;
  const model = kind === 'image' ? imageModel : textModel;
  const effort = kind !== 'image' && (details ? status?.inUse?.metadataReasoning !== false && status?.metadataEffort
    : status?.inUse?.reasoning !== false && status?.textEffort);
  // Covers: the text model researches the book and plans the covers, the image model draws them.
  const lines = kind === 'cover'
    ? [textModel && (effort ? t('ai.planModelInUseEffort', { model: textModel, effort: effortLabel(effort) }) : t('ai.planModelInUse', { model: textModel })),
      imageModel && t('ai.coverModelInUse', { model: imageModel })]
    : [model && (effort ? t('ai.modelInUseEffort', { model, effort: effortLabel(effort) }) : t('ai.modelInUse', { model }))];
  const { heading, disclosure } = dataWords(kind === 'image' ? drawer : writer, kind === 'cover' ? drawer : null);
  if (compact) {
    return html`
      <div class="ai-data compact" ref=${box}>
        <button type="button" class="icon-button ai-data-toggle" aria-expanded=${open} aria-label=${heading} title=${heading}
          onClick=${() => setOpen(!open)}>
          <span class="icon icon-info" aria-hidden="true"></span>
        </button>
        ${open && html`
          <div class="ai-data-pop" role="note">
            <p class="small"><strong>${heading}</strong></p>
            ${lines.filter(Boolean).map((line) => html`<p class="small">${line}</p>`)}
            <p class="small muted">${disclosure}</p>
          </div>`}
      </div>`;
  }
  return html`
    <div class="ai-data">
      <button type="button" class="ai-data-toggle" aria-expanded=${open} onClick=${() => setOpen(!open)}>
        <span class="icon icon-info" aria-hidden="true"></span>
        <span>${heading}</span>
        <span class=${`icon ${open ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
      </button>
      ${open && html`
        ${lines.filter(Boolean).map((line) => html`<p class="small">${line}</p>`)}
        <p class="small muted">${disclosure}</p>`}
    </div>`;
}

/**
 * The suggestions of Google Search that came with an answer Gemini wrote
 * from a search, shown as Google sends them: its terms ask for them,
 * unchanged, with the answer. Their HTML goes in a shadow root, so their
 * styles stay inside; the page's policy takes no <style> or style="", so
 * those come in through the CSS object model (a stylesheet object, and
 * each element's style), which it allows. Nothing of theirs runs.
 */
export function GoogleSuggestions({ search }) {
  const host = useRef(null);
  const list = (Array.isArray(search) ? search : []).filter((item) => typeof item === 'string' && item.trim() !== '');
  const markup = list.join('\n');
  useLayoutEffect(() => {
    const node = host.current;
    if (!node || !markup) return;
    const root = node.shadowRoot || node.attachShadow({ mode: 'open' });
    const sheets = [];
    const styled = [];
    const parts = [];
    for (const item of list) {
      const doc = new DOMParser().parseFromString(item, 'text/html');
      doc.querySelectorAll('style').forEach((style) => {
        try {
          const sheet = new CSSStyleSheet();
          sheet.replaceSync(style.textContent);
          sheets.push(sheet);
        } catch {
          // A sheet the browser can't read is left out.
        }
        style.remove();
      });
      doc.querySelectorAll('script, iframe, frame, object, embed, link, meta, base, form').forEach((element) => element.remove());
      doc.body.querySelectorAll('*').forEach((element) => {
        for (const { name } of [...element.attributes]) {
          if (name.toLowerCase().startsWith('on')) element.removeAttribute(name);
        }
        const style = element.getAttribute('style');
        if (style) {
          styled.push([element, style]);
          element.removeAttribute('style');
        }
        if (element.localName === 'a') {
          element.setAttribute('target', '_blank');
          element.setAttribute('rel', 'noopener noreferrer');
        }
      });
      parts.push(...[...doc.body.childNodes].map((child) => document.adoptNode(child)));
    }
    root.adoptedStyleSheets = sheets;
    root.replaceChildren(...parts);
    styled.forEach(([element, style]) => { element.style.cssText = style; });
  }, [markup]);
  if (!markup) return null;
  return html`<div class="google-suggestions" ref=${host}></div>`;
}

/** Failures that the next request would meet as well, so a run of requests stops at them. */
export const FINAL_FAILURES = new Set(['ai_not_configured', 'ai_openai_needed', 'ai_key_rejected', 'ai_quota',
  'ai_anthropic_key_rejected', 'ai_anthropic_quota', 'ai_gemini_key_rejected', 'ai_gemini_quota', 'ai_needs_curl', 'not_signed_in']);

/** The equal buttons the app uses to switch a dialog between sources or modes. */
export function SourceSwitch({ options, value, onChange, disabled = false, autofocus = false }) {
  return html`
    <div class="source-switch" role="group">
      ${options.map((option) => html`
        <button type="button" class="button" aria-pressed=${option.value === value} autofocus=${autofocus && option.value === value}
          disabled=${disabled && option.value !== value} onClick=${() => onChange(option.value)}>${option.label}</button>`)}
    </div>`;
}

// The notes stay as written while the page is open.
let metadataNotes = '';

/** The person's notes for the metadata, shared by one book's preview and the batch's. */
export function useMetadataNotes() {
  const [notes, setNotes] = useState(metadataNotes);
  return [notes, (value) => {
    metadataNotes = value;
    setNotes(value);
  }];
}

/** The person's notes, which add to the built-in instructions and come before them. */
export function MetadataNotes({ id, value, onChange, disabled }) {
  return html`
    <div class="field ai-notes">
      <label for=${id}>${t('ai.notesLabel')}</label>
      <textarea id=${id} rows="2" maxlength="1000" placeholder=${t('ai.metadataNotesPlaceholder')} value=${value} disabled=${disabled}
        onInput=${(event) => onChange(event.currentTarget.value)}></textarea>
    </div>`;
}

// Books of the library chosen as the style the AI keeps: the covers of a series' other books for its new covers, and
// the details of the series' other books (or the author's) for the text. The details stay chosen for the series while
// the page is open, so the next book of it starts with them; covers start with none chosen each time (kept false).
const keptPicks = new Map();
const pickName = (name) => String(name || '').trim().replace(/\s+/g, ' ').toLowerCase();
const PICK_ROUTES = { covers: ['ai/series-covers', 'covers'], books: ['ai/series-books', 'books'] };

/**
 * The library's books related to these ones (the other books of their
 * series, and for 'books' then the others by their authors) and those the
 * person chose, in the list's order.
 */
export function useLibraryPicks(kind, ids, seriesName, authors = [], { kept = true } = {}) {
  const key = `${kind}:${pickName(seriesName) || pickName(authors[0])}`;
  const [books, setBooks] = useState(null);
  const [chosen, setChosen] = useState(() => (kept && keptPicks.get(key)) || []);
  useEffect(() => {
    let alive = true;
    const [route, field] = PICK_ROUTES[kind];
    api(route, { ids, seriesName: seriesName || undefined, authors: authors.length ? authors : undefined }).then((result) => {
      if (alive) setBooks(result[field]);
    }, () => {
      if (alive) setBooks([]);
    });
    return () => { alive = false; };
  }, []);
  const choose = (next) => {
    if (kept) keptPicks.set(key, next);
    setChosen(next);
  };
  const listed = books || [];
  const ordered = listed.filter((book) => chosen.includes(book.id)).map((book) => book.id);
  return { books, chosen: ordered, choose, picked: listed.filter((book) => chosen.includes(book.id)) };
}

/** The books to tick as the style to keep, in one row of covers that scrolls sideways. */
export function LibraryPicks({ picks, max, title, hint = null, chosenText, disabled, compact = false }) {
  const { books, chosen, choose } = picks;
  // Compact: one line, the title then small covers without their names (Edit's Data, above the notes), only as many
  // as the line has room for, in the list's order (the series' books first); again when its width changes.
  const row = useRef(null);
  const [room, setRoom] = useState(null);
  const count = books ? books.length : 0;
  useLayoutEffect(() => {
    if (!compact || !row.current) return undefined;
    const measure = () => {
      const line = row.current;
      const cover = line && line.querySelector('.series-reference');
      if (!cover) return;
      const style = getComputedStyle(line);
      const gap = parseFloat(style.columnGap) || 0;
      const width = line.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
      // A cover's least width: those shown widen a little to end with the line when some are left out.
      const least = parseFloat(getComputedStyle(cover).minWidth) || cover.offsetWidth;
      setRoom(Math.max(1, Math.floor((width + gap) / (least + gap))));
    };
    measure();
    if (typeof ResizeObserver === 'undefined') return undefined;
    const watch = new ResizeObserver(measure);
    watch.observe(row.current);
    return () => watch.disconnect();
  }, [compact, count]);
  if (!books || !books.length) return null;
  const toggle = (id) => choose(chosen.includes(id) ? chosen.filter((other) => other !== id) : [...chosen, id]);
  const full = chosen.length >= max;
  const shown = compact && room !== null ? books.slice(0, room) : books;
  return html`
    <section class=${`series-references ${compact ? 'compact' : ''}`}>
      <h3 class="series-references-title">${title}</h3>
      ${!compact && (hint ? html`<p class="hint">${hint}</p>` : chosen.length > 0 && html`<p class="hint">${chosenText}</p>`)}
      <div class=${`series-references-row ${shown.length < books.length ? 'filled' : ''}`} role="group" aria-label=${title} ref=${row}>
        ${shown.map((book) => {
          const on = chosen.includes(book.id);
          const number = book.sameSeries !== false ? formatSeriesIndex(book.seriesIndex) : '';
          return html`
            <button type="button" key=${book.id} class=${`series-reference ${on ? 'selected' : ''}`} aria-pressed=${on}
              disabled=${disabled || (!on && full)} title=${book.title} onClick=${() => toggle(book.id)}>
              <span class="series-reference-frame">
                ${book.cover
                  ? html`<img src=${coverUrl(book.id, book.cover)} alt=${book.title} loading="lazy" />`
                  : html`<span class=${`cover placeholder series-reference-blank tone-${placeholderTone(book.id)}`}>
                      <span class="placeholder-title">${book.title}</span>
                    </span>`}
                ${on && html`<span class="series-reference-check"><span class="icon icon-check" aria-hidden="true"></span></span>`}
              </span>
              <span class="series-reference-label">${number ? `#${number}` : book.title}</span>
            </button>`;
        })}
      </div>
    </section>`;
}

/** Books of the library whose details are the style to keep, for the text and details of one book or a batch. */
export const MAX_STYLE_REFERENCES = 6;

export function StylePicks({ picks, disabled, compact = false }) {
  return html`
    <${LibraryPicks} picks=${picks} max=${MAX_STYLE_REFERENCES} disabled=${disabled} compact=${compact}
      title=${t(compact ? 'ai.keepStyleShort' : 'ai.keepStyleHeading')}
      hint=${t('ai.keepStyleHint')} chosenText=${t('ai.keepStyleChosen', { count: picks.chosen.length })} />`;
}

/** Each field of a preview as it is shown, for one book's preview and the batch's. */
export const PREVIEW_ROWS = [
  ['title', (p) => p.title],
  ['subtitle', (p) => p.subtitle],
  ['authors', (p) => p.authors.join(', ')],
  ['sortAuthor', (p) => p.sortAuthor],
  ['series', (p) => p.seriesName],
  ['seriesIndex', (p) => formatSeriesIndex(p.seriesIndex)],
  ['language', (p) => (p.language ? languageName(p.language) : null)],
  ['publisher', (p) => p.publisher],
  ['publishedDate', (p) => p.publishedDate],
  ['tags', (p) => p.tags.join(', ')],
  ['isbn', (p) => p.isbn],
  ['description', (p) => displayDescription(p.description)],
];

/** MetadataPreviewContent: every field as the preview would set it; the ones the conversation just changed are marked. */
export function PreviewRows({ preview, changed = null }) {
  if (!preview) return html`<p class="muted">${t('ai.previewEmpty')}</p>`;
  return html`
    <dl class="ai-preview">
      ${PREVIEW_ROWS.map(([field, value]) => {
        const text = value(preview);
        return html`
          <div class=${`${field === 'description' ? 'wide' : ''} ${changed && changed.has(field) ? 'changed' : ''}`}>
            <dt>${t(`edit.field.${field}`)}</dt>
            <dd class=${`${text ? '' : 'muted'} ${field === 'description' ? 'clamp' : ''}`}>${text || '-'}</dd>
          </div>`;
      })}
    </dl>`;
}

/** The fields whose shown value differs between two previews. */
export const changedFields = (before, after) => PREVIEW_ROWS
  .filter(([, value]) => (before ? value(before) || '' : '') !== (value(after) || '')).map(([field]) => field);

/** applyMetadataPreview in the app: the preview replaces the editor's fields; identifiers stay as they are. */
export function applyPreview(draft, preview) {
  const text = (value) => (value === null || value === undefined ? '' : String(value));
  return {
    ...draft,
    title: preview.title,
    subtitle: text(preview.subtitle),
    authors: preview.authors.join(', '),
    sortAuthor: text(preview.sortAuthor),
    seriesName: text(preview.seriesName),
    seriesIndex: text(preview.seriesIndex),
    language: preview.language ? languageName(preview.language) : '',
    publisher: text(preview.publisher),
    publishedDate: text(preview.publishedDate),
    tags: preview.tags.join(', '),
    isbn: text(preview.isbn),
    description: text(preview.description),
  };
}
