import { router, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import AppIcon from '../AppIcon';
import ChatPanel from './ChatPanel';
import { chatApi, INBOXES, OPEN_CHAT_EVENT, SUMMARY_POLL_MS } from '../../lib/chat';

/**
 * Floating chat buttons fixed at the bottom-right of a panel, each opening its own chat window.
 *
 * `inboxes` lists which buttons to show, e.g. ['customer'] for shoppers, ['shop', 'support'] for sellers,
 * ['admin'] for the admin team. `initialCounts` seeds the badges from shared Inertia props until the
 * first refresh. Badges refresh by polling /chat/summary (which also marks messages delivered); new
 * messages pop up a short notice. Other parts of the page open a chat with openChat() from lib/chat.
 */
export default function ChatDock({ inboxes: inboxList, initialCounts = {}, sharedProp = null }) {
  const lastSignature = useRef(null);
  // A stable list, so polling isn't restarted on every parent render.
  const inboxKey = inboxList.join(',');
  const inboxes = useMemo(() => inboxKey.split(','), [inboxKey]);
  const { url } = usePage();
  const [counts, setCounts] = useState(initialCounts);
  const [open, setOpen] = useState(null);
  const [target, setTarget] = useState(null);
  const [notice, setNotice] = useState(null);
  const seenLatest = useRef(null);
  const openRef = useRef(null);
  openRef.current = open;

  const refresh = useCallback(() => {
    if (document.visibilityState !== 'visible') {
      return;
    }

    chatApi
      .summary()
      .then((data) => {
        setCounts((current) => ({ ...current, ...data.unread }));

        // Keep server-rendered badges (sidebar, header) in step when unread counts change.
        const signature = JSON.stringify(data.unread);
        if (sharedProp && lastSignature.current !== null && signature !== lastSignature.current) {
          router.reload({ only: [sharedProp], preserveState: true, preserveScroll: true });
        }
        lastSignature.current = signature;

        const newest = data.latest?.[0];
        const lastSeen = seenLatest.current;
        seenLatest.current = Math.max(lastSeen ?? 0, newest?.id ?? 0);

        // Pop up the newest message unless it's the first check or its chat window is already open.
        if (lastSeen !== null && newest && newest.id > lastSeen && openRef.current !== newest.inbox && inboxes.includes(newest.inbox)) {
          setNotice(newest);
        }
      })
      .catch(() => {});
  }, [inboxes, sharedProp]);

  useEffect(() => {
    refresh();
    const timer = setInterval(refresh, SUMMARY_POLL_MS);
    document.addEventListener('visibilitychange', refresh);

    return () => {
      clearInterval(timer);
      document.removeEventListener('visibilitychange', refresh);
    };
  }, [refresh]);

  useEffect(() => {
    if (!notice) {
      return undefined;
    }

    const timer = setTimeout(() => setNotice(null), 7000);

    return () => clearTimeout(timer);
  }, [notice]);

  const show = useCallback(
    (inbox, nextTarget = null) => {
      if (!inboxes.includes(inbox)) {
        return;
      }

      setNotice(null);
      setOpen(inbox);
      setTarget(nextTarget ? { ...nextTarget, at: Date.now() } : null);
    },
    [inboxes],
  );

  // "Chat with seller" buttons elsewhere on the page.
  useEffect(() => {
    const onOpen = (event) => {
      const { inbox = 'customer', ...rest } = event.detail ?? {};
      show(inbox, Object.keys(rest).length ? rest : null);
    };
    window.addEventListener(OPEN_CHAT_EVENT, onOpen);

    return () => window.removeEventListener(OPEN_CHAT_EVENT, onOpen);
  }, [show]);

  // Links from notifications: ?chat=support&conversation=12
  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    const inbox = params.get('chat');

    if (inbox && inboxes.includes(inbox)) {
      const conversationId = Number(params.get('conversation')) || null;
      show(inbox, conversationId ? { conversationId } : null);
    }
  }, [url]); // eslint-disable-line react-hooks/exhaustive-deps

  // Escape closes the window.
  useEffect(() => {
    if (!open) {
      return undefined;
    }

    const onKey = (event) => event.key === 'Escape' && setOpen(null);
    document.addEventListener('keydown', onKey);

    return () => document.removeEventListener('keydown', onKey);
  }, [open]);

  // The full-page inbox already shows that chat: hide its floating button there.
  const path = url.split('?')[0];
  const visible = inboxes.filter((inbox) => !INBOXES[inbox].page || !path.startsWith(INBOXES[inbox].page));

  if (!visible.length) {
    return null;
  }

  return (
    <>
      {open && (
        <section
          className="fixed inset-0 z-[100000] flex flex-col overflow-hidden bg-white shadow-theme-xl sm:inset-auto sm:bottom-5 sm:right-5 sm:h-[min(620px,calc(100vh-2.5rem))] sm:w-[400px] sm:rounded-2xl sm:border sm:border-gray-200 dark:bg-gray-900 sm:dark:border-gray-800"
          role="dialog"
          aria-label={INBOXES[open].title}
        >
          <ChatPanel key={open} inbox={open} target={target} onClose={() => setOpen(null)} onActivity={refresh} />
        </section>
      )}

      {notice && !open && (
        <button
          type="button"
          onClick={() => show(notice.inbox, { conversationId: notice.conversation_id })}
          className="fixed bottom-24 right-4 z-[99997] w-[min(20rem,calc(100vw-2rem))] rounded-xl border border-gray-200 bg-white p-3 text-left shadow-theme-lg hover:bg-gray-50 sm:right-5 dark:border-gray-800 dark:bg-gray-900 dark:hover:bg-gray-800"
          role="status"
        >
          <span className="flex items-center gap-2 text-xs font-semibold text-brand-600 dark:text-brand-400">
            <AppIcon name={INBOXES[notice.inbox].icon} className="h-4 w-4" />
            New message · {INBOXES[notice.inbox].label}
          </span>
          <span className="mt-1 block truncate text-sm font-medium text-gray-900 dark:text-white">{notice.from}</span>
          <span className="block truncate text-xs text-gray-600 dark:text-gray-400">{notice.preview}</span>
        </button>
      )}

      <div className={`fixed bottom-4 right-4 z-[99996] flex flex-col items-end gap-2.5 sm:bottom-5 sm:right-5 ${open ? 'hidden' : ''}`}>
        {visible.map((inbox) => {
          const config = INBOXES[inbox];
          const count = counts[inbox] ?? 0;

          return (
            <button
              key={inbox}
              type="button"
              onClick={() => show(inbox)}
              aria-label={count ? `${config.label}, ${count} unread` : config.label}
              title={config.label}
              className={`group relative flex h-12 items-center gap-2 rounded-full pl-3.5 pr-3.5 text-white shadow-theme-lg transition hover:-translate-y-0.5 focus:outline-hidden focus:ring-4 sm:pr-4 ${config.accent ? 'bg-orange-500 hover:bg-orange-600 focus:ring-orange-500/30' : 'bg-brand-500 hover:bg-brand-600 focus:ring-brand-500/30'}`}
            >
              <AppIcon name={config.icon} className="h-5 w-5 shrink-0" strokeWidth={2} />
              <span className="hidden text-sm font-semibold sm:inline">{config.label}</span>
              {count > 0 && (
                <span className="absolute -right-1 -top-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-error-500 px-1 text-[11px] font-bold text-white ring-2 ring-white dark:ring-gray-900">
                  {count > 99 ? '99+' : count}
                </span>
              )}
            </button>
          );
        })}
      </div>
    </>
  );
}
