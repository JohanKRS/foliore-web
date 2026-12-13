// The person's conversations with the AI, whose work goes on on the server
// while the page is closed (AiConversationController): the one a dialog
// shows, followed while the AI works, and the list the header, the bar on a
// phone and the Conversations page show. The server starts the processes
// that do the work where it can; where it can't, the page starts them (kick),
// as any request that runs in the background.

import { useEffect, useLayoutEffect, useRef, useState } from './lib.js';
import { api, apiDetached, ApiError } from './api.js';
import { language } from './i18n.js';
import { summaryPart } from './edit-activity.js';
import { useAiStatus } from './views/ai.js';

/** How often a conversation the AI works on is asked again, and the list while something works or not. */
const FOLLOW_MS = 1500;
const LIST_WORKING_MS = 3000;
const LIST_IDLE_MS = 60000;
/** A process the page started is given this long to begin before another one is started for the same work. */
const KICK_PAUSE_MS = 8000;

/** A failure the server kept in the conversation, as the page shows an ApiError. */
export const asError = (failure) => (failure ? new ApiError(failure.status || 0, failure.code, failure.message || '', failure.details || {}) : null);

const kicked = new Map();

/** Starts the processes the server could not start itself, at most once in a while for each conversation. */
export function startRunners(kick) {
  for (const [id, count] of Object.entries(kick || {})) {
    if (Date.now() - (kicked.get(id) || 0) < KICK_PAUSE_MS) continue;
    kicked.set(id, Date.now());
    for (let started = 0; started < count; started += 1) apiDetached('ai/conversation-run', { id }).catch(() => {});
  }
}

// The list, shared by everything that shows it.
let list = null;
let listTimer = null;
let listing = null;
const listeners = new Set();

function publish(next) {
  list = next;
  for (const listener of listeners) listener(list);
}

/** Asks for the list now, and again later: soon while the AI works, seldom when it doesn't. */
export function refreshConversations() {
  clearTimeout(listTimer);
  listTimer = null;
  if (listing) return listing;
  listing = api('ai/conversations').then((result) => {
    startRunners(result.kick);
    publish(result.conversations);
  }, () => {}).finally(() => {
    listing = null;
    if (listeners.size) schedule();
  });
  return listing;
}

function schedule() {
  clearTimeout(listTimer);
  const working = (list || []).some((conversation) => conversation.status === 'working');
  listTimer = setTimeout(() => {
    if (document.visibilityState === 'hidden') schedule();
    else refreshConversations();
  }, working ? LIST_WORKING_MS : LIST_IDLE_MS);
}

if (typeof document !== 'undefined') {
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && listeners.size) refreshConversations();
  });
}

/** Forgets all conversation state for the next account to sign in on this page. */
export function resetConversations() {
  clearTimeout(listTimer);
  listTimer = null;
  listing = null;
  list = null;
  kicked.clear();
  opening = null;
}

/** One conversation changed in a dialog: the list shows it as it is now. */
function changed(conversation, { refresh = true } = {}) {
  if (!list) return;
  const row = { ...conversation };
  delete row.view;
  const previous = list.find((one) => one.id === row.id);
  // A poll can finish before the new list arrives. Drop the previous
  // part's caption as soon as the editor knows what just finished.
  if (row.kind === 'edit' && conversation.view?.part && summaryPart(previous?.summary) !== conversation.view.part) {
    row.summary = { part: conversation.view.part, covers: previous?.summary?.covers };
  }
  const others = list.filter((one) => one.id !== row.id);
  publish([{ ...(previous || { summary: {} }), ...row }, ...others]);
  // Refresh the summary only when needed (actions or status changes), not on every 1.5s working poll.
  if (refresh || (previous && previous.status !== row.status)) {
    refreshConversations();
  }
}

/**
 * The person's conversations, newest first; null until the first answer.
 * Without an API key there is no AI to follow: none, and nothing is asked
 * of the server (the ✦ and its list show only with a key).
 */
export function useConversations() {
  const ai = useAiStatus();
  const keyed = Boolean(ai && ai.hasApiKey);
  const [current, setCurrent] = useState(list);
  useEffect(() => {
    if (!keyed) return undefined;
    listeners.add(setCurrent);
    setCurrent(list);
    if (list === null || listTimer === null) refreshConversations();
    return () => {
      listeners.delete(setCurrent);
      if (!listeners.size) {
        clearTimeout(listTimer);
        listTimer = null;
      }
    };
  }, [keyed]);
  if (!keyed) return ai ? [] : null;
  return current;
}

export async function deleteConversation(id) {
  await api('ai/conversations/delete', { id });
  if (list) publish(list.filter((one) => one.id !== id));
}

/** Stops the AI's work in a conversation, from outside its dialog. */
export async function stopConversation(id) {
  const result = await api('ai/conversations/act', { id, action: 'stop' });
  startRunners(result.kick);
  if (result.conversation) changed(result.conversation);
}

/**
 * What the person applied from a conversation, from outside its dialog (a
 * preview saved with the book): kept with it, so it is not offered again.
 */
export async function markApplied(id, data) {
  const result = await api('ai/conversations/act', { id, action: 'applied', ...data });
  if (result.conversation) changed(result.conversation, { refresh: false });
}

/** Something came in the conversation since the person last saw it. */
export const isNew = (conversation) => conversation.updatedAt > conversation.seenAt;

/** The person saw these conversations as they are now, without opening them. */
export async function markSeen(ids) {
  if (list) publish(list.map((one) => (ids.includes(one.id) ? { ...one, seenAt: Math.max(one.seenAt, one.updatedAt) } : one)));
  await api('ai/conversations/seen', { ids }).catch(() => {});
}

/** Every conversation with something new is seen as it is now, without opening them: the ✦'s dot goes. */
export function markAllSeen() {
  const ids = (list || []).filter((one) => one.status !== 'working' && isNew(one)).map((one) => one.id);
  return ids.length ? markSeen(ids) : Promise.resolve();
}

// A conversation to open again (from the header, the bar or the Conversations page), until the screen that shows it takes it.
let opening = null;
const openers = new Set();

/** Where a conversation is had: a book's page (Edit on that book alone among them), the library, or the reader (a page of its own). */
export function conversationHref(conversation) {
  // The library's opens over whatever screen is shown.
  if (conversation.kind === 'library') return location.hash || '#/library';
  const book = encodeURIComponent(conversation.bookIds[0]);
  if (conversation.kind === 'reader') return `index.php?read=${book}&chat=1`;
  const own = conversation.kind === 'covers' || conversation.kind === 'metadata' || (conversation.kind === 'edit' && conversation.bookIds.length === 1);
  return own ? `#/book/${book}` : '#/library';
}

/**
 * Opens a conversation where it was had: a book's covers or details on the
 * book's page, a series or a batch in the library, the reader's in the
 * reader. The screen already showing that place takes it at once; with
 * navigate false, the one shown next does (after a question about unsaved
 * changes, say).
 */
export function openConversation(conversation, navigate = true) {
  opening = { conversation, at: Date.now() };
  for (const opener of openers) {
    if (opener(conversation)) {
      opening = null;
      return;
    }
  }
  if (!navigate) return;
  const href = conversationHref(conversation);
  if (href.startsWith('#')) {
    location.hash = href;
  } else {
    opening = null;
    location.href = href;
  }
}

/**
 * A screen that can show conversations: claims(conversation) says whether
 * it is one of its own, open(conversation) shows it. A conversation asked
 * for just before the screen came takes it too.
 */
export function useOpening(claims, open) {
  const latest = useRef(null);
  latest.current = { claims, open };
  // Claim the destination before the browser paints the underlying page.
  useLayoutEffect(() => {
    const opener = (conversation) => {
      if (!latest.current.claims(conversation)) return false;
      latest.current.open(conversation);
      return true;
    };
    if (opening && Date.now() - opening.at < 10000 && opener(opening.conversation)) opening = null;
    openers.add(opener);
    return () => openers.delete(opener);
  }, []);
}

/**
 * The conversation of a dialog: the newest of its kind about these books,
 * or the one asked for by id, followed while the AI works on it; act sends
 * what the person did. Undefined while it is looked for, null when there
 * is none yet (the first act makes it). With off, nothing is looked for: the
 * dialog is part of another, whose conversation it takes.
 */
export function useConversation(kind, bookIds, { id = null, off = false } = {}) {
  const [conversation, setConversation] = useState(undefined);
  const alive = useRef(true);
  const generation = useRef(0);
  // Started over (restart): the conversation the next act makes does the research again.
  const anew = useRef(false);
  useEffect(() => () => { alive.current = false; }, []);

  const take = (result, { refresh = true, gen = generation.current } = {}) => {
    startRunners(result.kick);
    if (!alive.current || gen !== generation.current) return result.conversation;
    setConversation(result.conversation);
    if (result.conversation) changed(result.conversation, { refresh });
    return result.conversation;
  };

  useEffect(() => {
    if (off) return;
    const gen = generation.current;
    const ask = id ? api('ai/conversations/get', { id, seen: true }) : api('ai/conversations/find', { kind, bookIds });
    ask.then((result) => take(result, { refresh: false, gen }), () => {
      if (alive.current && gen === generation.current) setConversation(null);
    });
  }, []);

  // Followed while the AI works; pauses while the tab is hidden and resumes immediately on return.
  useEffect(() => {
    if (!conversation || conversation.status !== 'working') return undefined;
    let timer = null;
    const gen = generation.current;
    const poll = () => {
      if (!alive.current || gen !== generation.current) return;
      if (document.visibilityState === 'hidden') return;
      api('ai/conversations/get', { id: conversation.id, seen: true }).then(
        (result) => take(result, { refresh: false, gen }),
        () => {
          if (alive.current && gen === generation.current) setConversation((now) => (now ? { ...now } : now));
        },
      );
    };
    const onVisible = () => {
      if (document.visibilityState === 'visible') {
        clearTimeout(timer);
        poll();
      }
    };
    if (document.visibilityState !== 'hidden') {
      timer = setTimeout(poll, FOLLOW_MS);
    }
    document.addEventListener('visibilitychange', onVisible);
    return () => {
      clearTimeout(timer);
      document.removeEventListener('visibilitychange', onVisible);
    };
  }, [conversation]);

  async function act(action, data = {}) {
    const gen = generation.current;
    const result = await api('ai/conversations/act', {
      ...(conversation ? { id: conversation.id } : { kind, bookIds, anew: anew.current || undefined }), action, uiLanguage: language(), ...data,
    });
    return take(result, { refresh: true, gen });
  }

  /** The next act starts a new conversation, from nothing; the one before stays in the list. */
  const restart = () => {
    generation.current += 1;
    anew.current = true;
    setConversation(null);
  };

  return { conversation, view: conversation ? conversation.view : null, act, restart, loading: !off && conversation === undefined };
}

/**
 * One part of a conversation that has several (a book's details and its
 * covers, kind edit): what that part's dialog sees and does, as if it were a
 * conversation of its own.
 */
export function conversationPart(shared, part) {
  return {
    conversation: shared.conversation,
    view: shared.view ? shared.view[part] : null,
    act: (action, data = {}) => shared.act(action, { part, ...data }),
    restart: shared.restart,
    loading: shared.loading,
  };
}
