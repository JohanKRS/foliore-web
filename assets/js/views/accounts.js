import { html, useEffect, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, t } from '../i18n.js';
import { formatDateTime } from '../format.js';
import { ChoiceGroup, Dialog, Notice, PasswordField, rememberUsername } from './common.js';
import { Avatar } from './avatar.js';

const roleOptions = () => [
  { value: 'member', label: t('accounts.roleMember') },
  { value: 'admin', label: t('accounts.roleAdmin') },
];

/** "Administrator" or "User". */
export function roleLabel(role) {
  return role === 'admin' ? t('accounts.roleAdmin') : t('accounts.roleMember');
}

/**
 * Settings › Accounts, for administrators: every account with its role and
 * state, and a form for a new one. The administrator picks a temporary
 * password; the person chooses their own at the first sign-in.
 */
export function AccountsSection({ onSignedOut }) {
  const [users, setUsers] = useState(null);
  const [error, setError] = useState(null);
  const [message, setMessage] = useState(null);
  // The open dialog: { kind: 'rename' | 'reset' | 'delete', user }.
  const [dialog, setDialog] = useState(null);

  async function reload() {
    try {
      setUsers((await api('users')).users);
      setError(null);
    } catch (failure) {
      if (failure.code === 'not_signed_in') return onSignedOut();
      setError(failure);
    }
    return undefined;
  }

  useEffect(() => {
    reload();
  }, []);

  async function setRole(user, role) {
    setMessage(null);
    setError(null);
    try {
      await api('users/role', { id: user.id, role });
      await reload();
    } catch (failure) {
      setError(failure);
    }
  }

  function done(text) {
    setDialog(null);
    setMessage(text);
    reload();
  }

  return html`
    <section class="settings-section" id="accounts-settings">
      <h2 class="section-title">${t('accounts.title')}</h2>
      <p class="muted">${t('accounts.intro')}</p>
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${message && html`<${Notice} tone="success">${message}<//>`}
      ${!users && !error && html`<p class="muted">${t('status.loading')}</p>`}
      ${users && html`
        <ul class="account-list">
          ${users.map((user) => html`
            <li class="account-row" key=${user.id}>
              <div class="account-name">
                <${Avatar} account=${user} />
                <strong translate="no">${user.username}</strong>
                <span class="account-tag">${roleLabel(user.role)}</span>
                ${user.you && html`<span class="account-tag you">${t('accounts.you')}</span>`}
              </div>
              <p class="account-state">${accountState(user)}</p>
              <div class="actions tight">
                <button type="button" class="button small" onClick=${() => setDialog({ kind: 'rename', user })}>${t('accounts.rename')}</button>
                ${!user.you && html`
                  <button type="button" class="button small" onClick=${() => setDialog({ kind: 'reset', user })}>${t('accounts.resetPassword')}</button>
                  <button type="button" class="button small" onClick=${() => setRole(user, user.role === 'admin' ? 'member' : 'admin')}>
                    ${user.role === 'admin' ? t('accounts.makeMember') : t('accounts.makeAdmin')}
                  </button>
                  ${!user.firstAccount && html`
                    <button type="button" class="button small danger" onClick=${() => setDialog({ kind: 'delete', user })}>${t('action.delete')}</button>`}`}
              </div>
            </li>`)}
        </ul>`}
      <${NewAccount} onCreated=${(user) => done(t('accounts.created', { name: user.username }))} />
      ${dialog && dialog.kind === 'rename' && html`
        <${RenameDialog} user=${dialog.user} onClose=${() => setDialog(null)} onDone=${() => done(t('accounts.renamed'))} />`}
      ${dialog && dialog.kind === 'reset' && html`
        <${ResetDialog} user=${dialog.user} onClose=${() => setDialog(null)}
          onDone=${() => done(t('accounts.resetDone', { name: dialog.user.username }))} />`}
      ${dialog && dialog.kind === 'delete' && html`
        <${DeleteDialog} user=${dialog.user} onClose=${() => setDialog(null)}
          onDone=${() => done(t('accounts.deleted', { name: dialog.user.username }))} />`}
    </section>`;
}

function accountState(user) {
  if (user.passwordState === 'new') return t('accounts.stateNew');
  if (user.passwordState === 'reset') return t('accounts.stateReset');
  if (!user.lastSignInAt) return t('accounts.stateNever');
  return t('accounts.stateLast', { date: formatDateTime(user.lastSignInAt * 1000) });
}

function NewAccount({ onCreated }) {
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [role, setRole] = useState('member');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const result = await api('users/create', { username: username.trim(), password, role });
      setUsername('');
      setPassword('');
      setRole('member');
      onCreated(result.user);
    } catch (failure) {
      setError(failure);
    } finally {
      setBusy(false);
    }
  }

  return html`
    <form class="account-new" onSubmit=${submit}>
      <h3 class="group-title">${t('accounts.newTitle')}</h3>
      <div class="field-row">
        <div class="field">
          <label for="new-account-name">${t('field.username')}</label>
          <input id="new-account-name" value=${username} onInput=${(event) => setUsername(event.currentTarget.value)}
            autocomplete="off" spellcheck="false" autocapitalize="off" maxlength="64" required />
        </div>
        <${PasswordField} id="new-account-password" label=${t('accounts.temporaryPassword')} value=${password}
          onInput=${setPassword} autocomplete="new-password" />
      </div>
      <p class="hint">${t('accounts.temporaryHint')}</p>
      <${ChoiceGroup} name="new-account-role" label=${t('accounts.role')} options=${roleOptions()} value=${role} onChange=${setRole} />
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <div class="actions">
        <button type="submit" class="button primary" disabled=${busy || username.trim() === '' || password.length < 8}>
          ${t('accounts.create')}
        </button>
      </div>
    </form>`;
}

function RenameDialog({ user, onClose, onDone }) {
  const [username, setUsername] = useState(user.username);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const result = await api('users/rename', { id: user.id, username: username.trim() });
      // The sign-in page of this browser then offers the new name.
      if (user.you) rememberUsername(result.user.username);
      onDone();
    } catch (failure) {
      setError(failure);
      setBusy(false);
    }
  }

  return html`
    <${Dialog} title=${t('accounts.renameTitle')} onClose=${busy ? () => {} : onClose} className="small">
      <form onSubmit=${submit}>
        <div class="field">
          <label for="rename-account">${t('field.username')}</label>
          <input id="rename-account" value=${username} onInput=${(event) => setUsername(event.currentTarget.value)}
            autocomplete="off" spellcheck="false" autocapitalize="off" maxlength="64" required autofocus />
          ${user.you && html`<p class="hint">${t('accounts.renameSelfHint')}</p>`}
        </div>
        ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
        <div class="actions end">
          <button type="button" class="button" onClick=${onClose} disabled=${busy}>${t('action.cancel')}</button>
          <button type="submit" class="button primary" disabled=${busy || username.trim() === ''}>${t('action.save')}</button>
        </div>
      </form>
    <//>`;
}

function ResetDialog({ user, onClose, onDone }) {
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await api('users/reset-password', { id: user.id, password });
      onDone();
    } catch (failure) {
      setError(failure);
      setBusy(false);
    }
  }

  return html`
    <${Dialog} title=${t('accounts.resetTitle', { name: user.username })} onClose=${busy ? () => {} : onClose} className="small">
      <form onSubmit=${submit}>
        <p>${t('accounts.resetBody')}</p>
        <${PasswordField} id="reset-account-password" label=${t('accounts.temporaryPassword')} value=${password}
          onInput=${setPassword} autocomplete="new-password" autofocus=${true} />
        ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
        <div class="actions end">
          <button type="button" class="button" onClick=${onClose} disabled=${busy}>${t('action.cancel')}</button>
          <button type="submit" class="button primary" disabled=${busy || password.length < 8}>${t('accounts.resetPassword')}</button>
        </div>
      </form>
    <//>`;
}

function DeleteDialog({ user, onClose, onDone }) {
  const [confirm, setConfirm] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await api('users/delete', { id: user.id, confirm: confirm.trim() });
      onDone();
    } catch (failure) {
      setError(failure);
      setBusy(false);
    }
  }

  return html`
    <${Dialog} title=${t('accounts.deleteTitle', { name: user.username })} onClose=${busy ? () => {} : onClose} className="small">
      <form onSubmit=${submit}>
        <p>${t('accounts.deleteBody')}</p>
        <div class="field">
          <label for="delete-account-confirm">${t('accounts.deleteConfirm', { name: user.username })}</label>
          <input id="delete-account-confirm" value=${confirm} onInput=${(event) => setConfirm(event.currentTarget.value)}
            autocomplete="off" spellcheck="false" autocapitalize="off" autofocus />
        </div>
        ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
        <div class="actions end">
          <button type="button" class="button" onClick=${onClose} disabled=${busy}>${t('action.cancel')}</button>
          <button type="submit" class="button danger-fill" disabled=${busy || confirm.trim() !== user.username}>${t('accounts.deleteAction')}</button>
        </div>
      </form>
    <//>`;
}

