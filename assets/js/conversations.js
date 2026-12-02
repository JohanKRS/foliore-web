// The person's conversations with the AI, whose work goes on on the server
// while the page is closed (AiConversationController): the one a dialog
// shows, followed while the AI works, and the list the header, the bar on a
// phone and the Conversations page show. The server starts the processes
// that do the work where it can; where it can't, the page starts them (kick),
// as any request that runs in the background.

import { useEffect, useRef, useState } from './lib.js';
import { api, apiDetached, ApiError } from './api.js';
import { language } from './i18n.js';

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

/** One conversation changed in a dialog: the list shows it as it is now. */
function changed(conversation) {
  if (!list) return;
  const row = { ...conversation };
  delete row.view;
  const others = list.filter((one) => one.id !== row.id);
  publish([{ ...(list.find((one) => one.id === row.id) || { summary: {} }), ...row }, ...others]);
  // Its summary comes with the next list.
  refreshConversations();
}

/** The person's conversations, newest first; null until the first answer. */
export function useConversations() {
  const [current, setCurrent] = useState(list);
  useEffect(() => {
    listeners.add(setCurrent);
    if (list === null || listTimer === null) refreshConversations();
    return () => {
      listeners.delete(setCurrent);
      if (!listeners.size) {
        clearTimeout(listTimer);
        listTimer = null;
      }
    };
  }, []);
  return current;
}

export async function deleteConversation(id) {
  await api('ai/conversations/delete', { id });
  if (list) publish(list.filter((one) => one.id !== id));
}

/**
 * The conversation of a dialog: the newest of its kind about these books,
 * or the one asked for by id, followed while the AI works on it; act sends
 * what the person did. Undefined while it is looked for, null when there
 * is none yet (the first act makes it).
 */
export function useConversation(kind, bookIds, { id = null } = {}) {
  const [conversation, setConversation] = useState(undefined);
  const alive = useRef(true);
  const visible = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);

  const take = (result) => {
    startRunners(result.kick);
    if (alive.current) setConversation(result.conversation);
    if (result.conversation) changed(result.conversation);
    return result.conversation;
  };

  useEffect(() => {
    const ask = id ? api('ai/conversations/get', { id, seen: true }) : api('ai/conversations/find', { kind, bookIds });
    ask.then(take, () => { if (alive.current) setConversation(null); });
  }, []);

  // Followed while the AI works; seen while the page is in sight.
  useEffect(() => {
    if (!conversation || conversation.status !== 'working') return undefined;
    const timer = setTimeout(() => {
      visible.current = document.visibilityState !== 'hidden';
      api('ai/conversations/get', { id: conversation.id, seen: visible.current }).then(take, () => {
        // A failed poll is asked again a moment later.
        if (alive.current) setConversation((now) => (now ? { ...now } : now));
      });
    }, FOLLOW_MS);
    return () => clearTimeout(timer);
  }, [conversation]);

  async function act(action, data = {}) {
    const result = await api('ai/conversations/act', {
      ...(conversation ? { id: conversation.id } : { kind, bookIds }), action, uiLanguage: language(), ...data,
    });
    return take(result);
  }

  return { conversation, view: conversation ? conversation.view : null, act, loading: conversation === undefined };
}
