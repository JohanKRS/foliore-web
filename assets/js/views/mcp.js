// Settings › MCP connector: the account's token for an assistant such as
// Claude, which then reads and changes this account's books and asks
// Foliore's AI for their details and covers (app/src/Mcp). The token comes
// with the answer that makes it and is shown once, as the connector's
// address and as the command for Claude Code.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, t } from '../i18n.js';
import { formatDateTime } from '../format.js';
import { ConfirmDialog, Notice } from './common.js';

async function copyText(text, input) {
  try {
    await navigator.clipboard.writeText(text);
    return true;
  } catch {
    // Plain HTTP has no clipboard API: the old way, from the field itself.
    try {
      input.focus();
      input.select();
      return document.execCommand('copy');
    } catch {
      return false;
    }
  }
}

function CopyField({ id, label, value }) {
  const input = useRef(null);
  const [copied, setCopied] = useState(false);
  const copy = async () => {
    if (await copyText(value, input.current)) {
      setCopied(true);
      setTimeout(() => setCopied(false), 2500);
    }
  };
  return html`
    <div class="field">
      <label for=${id}>${label}</label>
      <div class="share-link">
        <input ref=${input} id=${id} type="text" readonly value=${value} spellcheck="false" translate="no"
          onFocus=${(event) => event.currentTarget.select()} />
        <button type="button" class="button" onClick=${copy}>
          <span class=${`icon icon-${copied ? 'check' : 'copy'}`} aria-hidden="true"></span>
          <span role="status">${copied ? t('share.copied') : t('action.copy')}</span>
        </button>
      </div>
    </div>`;
}

export function McpSection() {
  const [data, setData] = useState(null);
  const [made, setMade] = useState(null);
  const [error, setError] = useState(null);
  const [asking, setAsking] = useState(null);
  const [info, setInfo] = useState(false);

  useEffect(() => {
    api('mcp').then(setData, setError);
  }, []);

  async function generate() {
    const result = await api('mcp/token', {});
    setData(result);
    setMade(result);
    setAsking(null);
  }

  async function revoke() {
    setData(await api('mcp/revoke', {}));
    setMade(null);
    setAsking(null);
  }

  const mcp = data?.mcp;
  const status = !mcp ? t('mcp.none')
    : mcp.lastUsedAt ? t('mcp.used', { created: formatDateTime(mcp.createdAt), used: formatDateTime(mcp.lastUsedAt) })
      : t('mcp.unused', { created: formatDateTime(mcp.createdAt) });
  const command = made && `claude mcp add --transport http ${made.name} ${made.url} --header "Authorization: Bearer ${made.token}"`;

  return html`
    <section class="settings-section" id="mcp-settings">
      <h2 class="section-title with-info">
        <span>${t('mcp.title')}</span>
        <button type="button" class="title-info" aria-expanded=${info} aria-label=${t('mcp.about')} title=${t('mcp.about')}
          onClick=${() => setInfo(!info)}>
          <span class="icon icon-info" aria-hidden="true"></span>
        </button>
      </h2>
      ${info && html`<p class="small muted">${t('mcp.what')}</p>`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${!data && !error && html`<p class="muted">${t('status.loading')}</p>`}
      ${data && html`
        <p class="muted mcp-status">${status}</p>
        ${made && html`
          <div class="mcp-made">
            <${CopyField} id="mcp-connector-url" label=${t('mcp.connectorUrl')} value=${made.connectorUrl} />
            <${CopyField} id="mcp-claude-code" label=${t('mcp.claudeCode')} value=${command} />
            <${Notice} tone="warning">${t('mcp.once')}<//>
          </div>`}
        <div class="actions">
          ${mcp && html`<button type="button" class="button danger" onClick=${() => setAsking('revoke')}>${t('mcp.revoke')}</button>`}
          <button type="button" class="button primary" onClick=${() => (mcp ? setAsking('replace') : generate().catch(setError))}>
            ${mcp ? t('mcp.replace') : t('mcp.generate')}
          </button>
        </div>`}
      ${asking === 'replace' && html`
        <${ConfirmDialog} title=${t('mcp.replaceTitle')} body=${t('mcp.replaceBody')} confirmLabel=${t('mcp.replace')} danger=${false}
          onClose=${() => setAsking(null)} onConfirm=${generate} />`}
      ${asking === 'revoke' && html`
        <${ConfirmDialog} title=${t('mcp.revokeTitle')} body=${t('mcp.revokeBody')} confirmLabel=${t('mcp.revoke')}
          onClose=${() => setAsking(null)} onConfirm=${revoke} />`}
    </section>`;
}
