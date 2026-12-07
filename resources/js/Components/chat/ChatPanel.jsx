import { Link } from '@inertiajs/react';
import { Fragment, useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import AppIcon from '../AppIcon';
import { initials } from '../../lib/format';
import { chatApi, dayLabel, errorMessage, INBOXES, LIST_POLL_MS, listTime, messageTime, receiptOf, THREAD_POLL_MS, validateImage } from '../../lib/chat';

/**
 * A complete chat client for one inbox: conversation list, thread and (for sellers) new support requests.
 *
 * layout="dock" — one view at a time, inside the floating chat window.
 * layout="page" — list and thread side by side on large screens (full-page inboxes).
 *
 * `target` opens something right away: { conversationId } or { shopId, productId, orderId } (customers).
 * `onActivity` is called whenever unread counts may have changed, so badges refresh.
 */
export default function ChatPanel({ inbox, layout = 'dock', target = null, onClose, onActivity }) {
  const config = INBOXES[inbox];
  const [activeId, setActiveId] = useState(target?.conversationId ?? null);
  const [composeSupport, setComposeSupport] = useState(false);
  const [starting, setStarting] = useState(null);
  const [refreshKey, setRefreshKey] = useState(0);
  const page = layout === 'page';

  // Customers tapping "Chat with seller": open (or reuse) the thread with that shop.
  useEffect(() => {
    if (target?.conversationId) {
      setActiveId(target.conversationId);
      setComposeSupport(false);
    } else if (target?.compose) {
      setComposeSupport(true);
      setActiveId(null);
    } else if (target?.shopId) {
      setStarting({ loading: true, error: null });
      chatApi
        .startWithShop({ shop_id: target.shopId, product_id: target.productId ?? null, seller_order_id: target.orderId ?? null })
        .then((conversation) => {
          setStarting(null);
          setComposeSupport(false);
          setActiveId(conversation.id);
          setRefreshKey((key) => key + 1);
        })
        .catch((error) => setStarting({ loading: false, error: errorMessage(error, 'Could not open this chat.') }));
    }
  }, [target]);

  const changed = useCallback(() => {
    setRefreshKey((key) => key + 1);
    onActivity?.();
  }, [onActivity]);

  const showList = page || (!activeId && !composeSupport);
  const showDetail = activeId || composeSupport;

  return (
    <div className={`relative flex h-full min-h-0 flex-col bg-white dark:bg-gray-900 ${page ? 'overflow-hidden rounded-2xl border border-gray-200 dark:border-gray-800' : ''}`}>
      {!page && (
        <header className="flex items-center gap-2 bg-brand-600 px-3 py-3 text-white">
          {(activeId || composeSupport) && (
            <button type="button" onClick={() => { setActiveId(null); setComposeSupport(false); }} className="flex h-9 w-9 items-center justify-center rounded-full hover:bg-white/15" aria-label="Back to conversations">
              <AppIcon name="back" className="h-5 w-5" strokeWidth={2.2} />
            </button>
          )}
          <AppIcon name={config.icon} className="ml-1 h-5 w-5 shrink-0" />
          <h2 className="min-w-0 flex-1 truncate text-base font-semibold">{config.title}</h2>
          {config.page && (
            <Link href={config.page} className="flex h-9 w-9 items-center justify-center rounded-full hover:bg-white/15" aria-label="Open full page" title="Open full page">
              <AppIcon name="expand" className="h-4.5 w-4.5" />
            </Link>
          )}
          <button type="button" onClick={onClose} className="flex h-9 w-9 items-center justify-center rounded-full hover:bg-white/15" aria-label="Close chat">
            <AppIcon name="x" className="h-5 w-5" strokeWidth={2.2} />
          </button>
        </header>
      )}

      {starting && (
        <div className={`px-4 py-3 text-sm ${starting.error ? 'bg-error-50 text-error-700 dark:bg-error-500/10 dark:text-error-400' : 'bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-300'}`} role="status">
          {starting.error ?? 'Opening chat…'}
        </div>
      )}

      <div className={`min-h-0 flex-1 ${page ? 'grid lg:grid-cols-[340px_1fr]' : 'flex flex-col'}`}>
        {showList && (
          <div className={`min-h-0 flex-col ${page ? `border-gray-100 lg:flex lg:border-r dark:border-gray-800 ${showDetail ? 'hidden' : 'flex'}` : 'flex flex-1'}`}>
            <ConversationList
              inbox={inbox}
              activeId={activeId}
              refreshKey={refreshKey}
              onOpen={(id) => { setComposeSupport(false); setActiveId(id); }}
              onCompose={inbox === 'support' ? () => { setActiveId(null); setComposeSupport(true); } : null}
            />
          </div>
        )}

        {page && !showDetail && (
          <div className="hidden min-h-0 items-center justify-center p-8 text-center text-sm text-gray-500 lg:flex">
            <div>
              <AppIcon name={config.icon} className="mx-auto h-10 w-10 text-gray-300 dark:text-gray-700" />
              <p className="mt-3">Select a conversation to read and reply.</p>
            </div>
          </div>
        )}

        {composeSupport && <NewSupportRequest onCancel={() => setComposeSupport(false)} onCreated={(conversation) => { setComposeSupport(false); setActiveId(conversation.id); changed(); }} />}

        {activeId && !composeSupport && (
          <Thread
            key={activeId}
            conversationId={activeId}
            inbox={inbox}
            page={page}
            onBack={() => setActiveId(null)}
            onChanged={changed}
          />
        )}
      </div>
    </div>
  );
}

function Avatar({ src, name, accent, icon = null }) {
  if (icon) {
    return (
      <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-orange-100 text-orange-600 dark:bg-orange-500/15 dark:text-orange-300">
        <AppIcon name={icon} className="h-5 w-5" />
      </span>
    );
  }

  if (src) {
    return <img src={src} alt="" className="h-10 w-10 shrink-0 rounded-full object-cover" />;
  }

  return (
    <span className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-sm font-semibold ${accent ? 'bg-orange-100 text-orange-700 dark:bg-orange-500/15 dark:text-orange-300' : 'bg-brand-100 text-brand-700 dark:bg-brand-500/15 dark:text-brand-300'}`}>
      {initials(name)}
    </span>
  );
}

function ConversationList({ inbox, activeId, refreshKey, onOpen, onCompose }) {
  const config = INBOXES[inbox];
  const isSupport = inbox === 'support' || inbox === 'admin';
  const [search, setSearch] = useState('');
  const defaultFilter = isSupport ? 'open' : 'all';
  const [filter, setFilter] = useState(defaultFilter);
  const [state, setState] = useState({ loading: true, error: null, items: [] });
  const searchRef = useRef(search);
  searchRef.current = search;

  const load = useCallback(
    (quiet = false) => {
      if (!quiet) {
        setState((current) => ({ ...current, loading: true, error: null }));
      }

      const params = { q: searchRef.current || undefined, unread: filter === 'unread' ? 1 : undefined, status: isSupport && filter !== 'all' && filter !== 'unread' ? filter : undefined };

      return chatApi
        .inbox(inbox, params)
        .then((response) => setState({ loading: false, error: null, items: response.data }))
        .catch((error) => setState((current) => ({ ...current, loading: false, error: quiet && current.items.length ? null : errorMessage(error, 'Could not load conversations.') })));
    },
    [inbox, filter, isSupport],
  );

  useEffect(() => {
    load();
  }, [load, refreshKey]);

  // Debounced search.
  useEffect(() => {
    const timer = setTimeout(() => load(true), 300);

    return () => clearTimeout(timer);
  }, [search]); // eslint-disable-line react-hooks/exhaustive-deps

  // Keep the list fresh while it's on screen.
  useEffect(() => {
    const timer = setInterval(() => document.visibilityState === 'visible' && load(true), LIST_POLL_MS);

    return () => clearInterval(timer);
  }, [load]);

  const filters = isSupport
    ? [['open', 'Open'], ['closed', 'Closed'], ['unread', 'Unread'], ['all', 'All']]
    : [['all', 'All'], ['unread', 'Unread']];

  return (
    <>
      <div className="space-y-2 border-b border-gray-100 p-3 dark:border-gray-800">
        <div className="flex gap-2">
          <label className="relative flex-1">
            <span className="sr-only">{config.searchHint}</span>
            <AppIcon name="search" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
            <input
              type="search"
              value={search}
              onChange={(event) => setSearch(event.target.value)}
              placeholder={config.searchHint}
              className="h-10 w-full rounded-lg border border-gray-200 bg-gray-50 pl-9 pr-3 text-sm text-gray-800 placeholder:text-gray-400 focus:border-brand-300 focus:bg-white focus:outline-hidden focus:ring-3 focus:ring-brand-500/10 dark:border-gray-800 dark:bg-white/[0.03] dark:text-white/90"
            />
          </label>
          {onCompose && (
            <button type="button" onClick={onCompose} className="flex h-10 shrink-0 items-center gap-1.5 rounded-lg bg-orange-500 px-3 text-sm font-medium text-white hover:bg-orange-600">
              <AppIcon name="plus" className="h-4 w-4" strokeWidth={2.2} />
              New
            </button>
          )}
        </div>
        <div className="flex gap-1.5" role="tablist" aria-label="Filter conversations">
          {filters.map(([value, label]) => (
            <button
              key={value}
              type="button"
              role="tab"
              aria-selected={filter === value}
              onClick={() => setFilter(value)}
              className={`rounded-full px-3 py-1 text-xs font-medium ${filter === value ? 'bg-brand-500 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200 dark:bg-white/5 dark:text-gray-400'}`}
            >
              {label}
            </button>
          ))}
        </div>
      </div>

      <div className="relative min-h-0 flex-1 overflow-y-auto overscroll-contain">
        {state.loading && !state.items.length ? (
          <ul className="space-y-1 p-3" aria-label="Loading conversations">
            {[0, 1, 2, 3].map((row) => (
              <li key={row} className="flex animate-pulse items-center gap-3 p-2">
                <span className="h-10 w-10 rounded-full bg-gray-100 dark:bg-white/5" />
                <span className="flex-1 space-y-2">
                  <span className="block h-3 w-1/2 rounded bg-gray-100 dark:bg-white/5" />
                  <span className="block h-3 w-3/4 rounded bg-gray-100 dark:bg-white/5" />
                </span>
              </li>
            ))}
          </ul>
        ) : state.error ? (
          <div className="p-6 text-center">
            <p className="text-sm text-error-600 dark:text-error-400">{state.error}</p>
            <button type="button" onClick={() => load()} className="mt-3 text-sm font-medium text-brand-600 dark:text-brand-400">Try again</button>
          </div>
        ) : state.items.length === 0 ? (
          <div className="px-6 py-10 text-center">
            <AppIcon name={config.icon} className="mx-auto h-10 w-10 text-gray-300 dark:text-gray-700" />
            <p className="mt-3 text-sm font-medium text-gray-800 dark:text-white/90">{search || filter !== defaultFilter ? 'Nothing matches' : config.empty}</p>
            <p className="mt-1 text-xs text-gray-500">{search || filter !== defaultFilter ? 'Try another search or filter.' : config.emptyHint}</p>
            {onCompose && !search && (
              <button type="button" onClick={onCompose} className="mt-4 rounded-lg bg-orange-500 px-4 py-2 text-sm font-medium text-white hover:bg-orange-600">Contact support</button>
            )}
          </div>
        ) : (
          <ul className="divide-y divide-gray-100 dark:divide-gray-800">
            {state.items.map((item) => (
              <li key={item.id}>
                <button
                  type="button"
                  onClick={() => onOpen(item.id)}
                  className={`flex w-full items-start gap-3 px-3 py-3 text-left hover:bg-gray-50 dark:hover:bg-white/[0.03] ${activeId === item.id ? 'bg-brand-50/70 dark:bg-brand-500/10' : ''}`}
                >
                  <Avatar src={item.avatar_url} name={item.title} accent={inbox === 'support' || inbox === 'admin'} icon={inbox === 'support' ? 'headset' : null} />
                  <span className="min-w-0 flex-1">
                    <span className="flex items-baseline justify-between gap-2">
                      <span className={`truncate text-sm ${item.unread_count ? 'font-semibold text-gray-900 dark:text-white' : 'font-medium text-gray-700 dark:text-gray-300'}`}>{item.title}</span>
                      <span className="shrink-0 text-[11px] text-gray-400">{listTime(item.last_message_at)}</span>
                    </span>
                    {(inbox === 'admin' || item.product || item.order || item.status === 'closed') && (
                      <span className="mt-0.5 flex flex-wrap items-center gap-1">
                        {inbox === 'admin' && <span className="truncate text-xs text-gray-600 dark:text-gray-400">{item.subtitle}</span>}
                        {item.order && <span className="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600 dark:bg-white/5 dark:text-gray-400">Order {item.order.reference}</span>}
                        {!item.order && item.product && <span className="max-w-[12rem] truncate rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600 dark:bg-white/5 dark:text-gray-400">{item.product.name}</span>}
                        {item.status === 'closed' && <span className="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-500 dark:bg-white/5">Closed</span>}
                      </span>
                    )}
                    <span className="mt-0.5 flex items-center justify-between gap-2">
                      <span className={`truncate text-xs ${item.unread_count ? 'text-gray-800 dark:text-gray-200' : 'text-gray-500'}`}>
                        {item.last_message ? (
                          <>
                            {item.last_message.outgoing && 'You: '}
                            {item.last_message.has_image && <AppIcon name="image" className="-mt-0.5 mr-1 inline h-3.5 w-3.5" />}
                            {item.last_message.preview}
                          </>
                        ) : (
                          'No messages yet'
                        )}
                      </span>
                      {item.unread_count > 0 && (
                        <span className="flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-error-500 px-1.5 text-[10px] font-bold text-white" aria-label={`${item.unread_count} unread`}>
                          {item.unread_count > 99 ? '99+' : item.unread_count}
                        </span>
                      )}
                    </span>
                  </span>
                </button>
              </li>
            ))}
          </ul>
        )}
      </div>
    </>
  );
}

function mergeMessages(current, incoming) {
  const byId = new Map(current.map((message) => [message.id, message]));
  incoming.forEach((message) => byId.set(message.id, message));

  return [...byId.values()].sort((a, b) => a.id - b.id);
}

function ReceiptTicks({ status }) {
  if (!status) {
    return null;
  }

  const label = { sent: 'Sent', delivered: 'Delivered', read: 'Read' }[status];

  return (
    <span title={label} aria-label={label} className={`inline-flex ${status === 'read' ? 'text-sky-300' : 'text-white/70'}`}>
      <AppIcon name={status === 'sent' ? 'check' : 'checks'} className="h-3.5 w-3.5" strokeWidth={2.2} />
    </span>
  );
}

function Thread({ conversationId, inbox, page, onBack, onChanged }) {
  const [conversation, setConversation] = useState(null);
  const [messages, setMessages] = useState([]);
  const [hasOlder, setHasOlder] = useState(false);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState(null);
  const [loadingOlder, setLoadingOlder] = useState(false);
  const [lightbox, setLightbox] = useState(null);
  const [statusBusy, setStatusBusy] = useState(false);
  const scroller = useRef(null);
  const stickToBottom = useRef(true);
  const lastId = useRef(0);
  const restoreFrom = useRef(null);

  const apply = useCallback((data, incoming) => {
    setConversation(data);
    setMessages((current) => {
      const merged = mergeMessages(current, incoming);
      lastId.current = merged.length ? merged[merged.length - 1].id : 0;

      return merged;
    });
  }, []);

  // First load.
  useEffect(() => {
    let cancelled = false;
    setLoading(true);
    chatApi
      .conversation(conversationId, { read: 1 })
      .then((data) => {
        if (cancelled) {
          return;
        }

        stickToBottom.current = true;
        apply(data, data.messages);
        setHasOlder(data.has_older);
        setLoadError(null);
        onChanged?.();
      })
      .catch((error) => !cancelled && setLoadError(errorMessage(error, 'Could not open this conversation.')))
      .finally(() => !cancelled && setLoading(false));

    return () => {
      cancelled = true;
    };
  }, [conversationId]); // eslint-disable-line react-hooks/exhaustive-deps

  // Real-time sync: ask for anything newer every few seconds; only mark read while the tab is visible.
  useEffect(() => {
    if (loading || loadError) {
      return undefined;
    }

    const tick = () => {
      const visible = document.visibilityState === 'visible';
      chatApi
        .conversation(conversationId, { after_id: lastId.current, read: visible ? 1 : 0 })
        .then((data) => {
          if (data.messages.length) {
            const box = scroller.current;
            stickToBottom.current = !box || box.scrollHeight - box.scrollTop - box.clientHeight < 120;
            onChanged?.();
          }

          apply(data, data.messages);
        })
        .catch(() => {});
    };
    const timer = setInterval(tick, THREAD_POLL_MS);
    const onVisible = () => document.visibilityState === 'visible' && tick();
    document.addEventListener('visibilitychange', onVisible);

    return () => {
      clearInterval(timer);
      document.removeEventListener('visibilitychange', onVisible);
    };
  }, [conversationId, loading, loadError, apply, onChanged]);

  // Keep the view pinned to the newest message, or where it was after loading older ones.
  useLayoutEffect(() => {
    const box = scroller.current;

    if (!box) {
      return;
    }

    if (restoreFrom.current !== null) {
      box.scrollTop = box.scrollHeight - restoreFrom.current;
      restoreFrom.current = null;
    } else if (stickToBottom.current) {
      box.scrollTop = box.scrollHeight;
    }
  }, [messages]);

  const loadOlder = () => {
    if (!messages.length) {
      return;
    }

    setLoadingOlder(true);
    chatApi
      .conversation(conversationId, { before_id: messages[0].id })
      .then((data) => {
        restoreFrom.current = scroller.current ? scroller.current.scrollHeight - scroller.current.scrollTop : null;
        stickToBottom.current = false;
        setMessages((current) => mergeMessages(current, data.messages));
        setHasOlder(data.has_older);
      })
      .catch(() => {})
      .finally(() => setLoadingOlder(false));
  };

  const sent = (data) => {
    stickToBottom.current = true;
    apply(data.conversation, data.messages);
    onChanged?.();
  };

  const toggleStatus = () => {
    setStatusBusy(true);
    chatApi
      .setStatus(conversationId, conversation.status === 'closed' ? 'open' : 'closed')
      .then((data) => {
        setConversation((current) => ({ ...current, ...data }));
        onChanged?.();
      })
      .catch(() => {})
      .finally(() => setStatusBusy(false));
  };

  if (loading) {
    return (
      <div className="flex min-h-0 flex-1 items-center justify-center p-8 text-sm text-gray-500" role="status">
        Loading conversation…
      </div>
    );
  }

  if (loadError || !conversation) {
    return (
      <div className="flex min-h-0 flex-1 flex-col items-center justify-center gap-3 p-8 text-center">
        <p className="text-sm text-error-600 dark:text-error-400">{loadError}</p>
        <button type="button" onClick={onBack} className="text-sm font-medium text-brand-600 dark:text-brand-400">Back to conversations</button>
      </div>
    );
  }

  const isSupport = inbox === 'support' || inbox === 'admin';
  const lastOutgoingId = [...messages].reverse().find((message) => message.outgoing)?.id;
  let previousDay = null;

  return (
    <div className="flex min-h-0 flex-1 flex-col">
      <div className="flex items-center gap-3 border-b border-gray-100 px-3 py-2.5 dark:border-gray-800">
        {page && (
          <button type="button" onClick={onBack} className="flex h-8 w-8 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 lg:hidden dark:hover:bg-white/5" aria-label="Back to conversations">
            <AppIcon name="back" className="h-5 w-5" strokeWidth={2.2} />
          </button>
        )}
        <Avatar src={conversation.avatar_url} name={conversation.title} accent={isSupport} icon={inbox === 'support' ? 'headset' : null} />
        <div className="min-w-0 flex-1">
          {inbox === 'customer' && conversation.shop ? (
            <Link href={`/shops/${conversation.shop.slug}`} className="block truncate text-sm font-semibold text-gray-900 hover:text-brand-600 dark:text-white">
              {conversation.title}
            </Link>
          ) : (
            <p className="truncate text-sm font-semibold text-gray-900 dark:text-white">{conversation.title}</p>
          )}
          <p className="flex min-w-0 items-center text-xs text-gray-500">
            <span className="truncate">{conversation.subtitle}</span>
            {isSupport && (
              <span className={`ml-2 shrink-0 rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase ${conversation.status === 'closed' ? 'bg-gray-100 text-gray-500 dark:bg-white/5' : 'bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-400'}`}>
                {conversation.status}
              </span>
            )}
          </p>
        </div>
        {isSupport && (
          <button type="button" onClick={toggleStatus} disabled={statusBusy} className="shrink-0 rounded-lg border border-gray-200 px-2.5 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
            {conversation.status === 'closed' ? 'Reopen' : 'Mark resolved'}
          </button>
        )}
      </div>

      <ContextBar conversation={conversation} inbox={inbox} />

      <div ref={scroller} className="relative min-h-0 flex-1 overflow-y-auto overscroll-contain bg-gray-50 px-3 py-3 dark:bg-gray-950/40" aria-live="polite" aria-label="Messages">
        {hasOlder && (
          <div className="mb-3 text-center">
            <button type="button" onClick={loadOlder} disabled={loadingOlder} className="rounded-full bg-white px-3 py-1 text-xs font-medium text-gray-600 shadow-theme-xs hover:bg-gray-100 disabled:opacity-60 dark:bg-white/5 dark:text-gray-300">
              {loadingOlder ? 'Loading…' : 'Load earlier messages'}
            </button>
          </div>
        )}

        {messages.length === 0 && (
          <p className="py-10 text-center text-sm text-gray-500">{inbox === 'customer' ? `Say hello to ${conversation.title}!` : 'No messages yet.'}</p>
        )}

        <ol className="space-y-2">
          {messages.map((message) => {
            const day = dayLabel(message.created_at);
            const showDay = day !== previousDay;
            previousDay = day;
            const receipt = receiptOf(message, conversation.receipts);

            return (
              <Fragment key={message.id}>
                {showDay && (
                  <li className="py-2 text-center" aria-hidden="true">
                    <span className="rounded-full bg-gray-200/70 px-2.5 py-0.5 text-[11px] font-medium text-gray-600 dark:bg-white/10 dark:text-gray-400">{day}</span>
                  </li>
                )}
                <li className={`flex ${message.outgoing ? 'justify-end' : 'justify-start'}`}>
                  <div className={`max-w-[82%] rounded-2xl px-3 py-2 text-sm shadow-theme-xs ${message.outgoing ? 'rounded-br-md bg-brand-500 text-white' : 'rounded-bl-md bg-white text-gray-800 dark:bg-white/10 dark:text-white/90'}`}>
                    {(!message.outgoing || inbox === 'admin') && (
                      <p className={`mb-0.5 text-[11px] font-semibold ${message.outgoing ? 'text-brand-100' : 'text-brand-600 dark:text-brand-300'}`}>
                        {message.sender}
                        {message.auto_reply && <span className="ml-1 font-normal opacity-75">· Auto-reply</span>}
                      </p>
                    )}
                    {message.image_url && (
                      <button type="button" onClick={() => setLightbox(message.image_url)} className="mb-1 block overflow-hidden rounded-lg" aria-label="View photo">
                        <img src={message.image_url} alt="Photo attachment" loading="lazy" className="max-h-60 w-full max-w-[16rem] object-cover" onLoad={() => stickToBottom.current && scroller.current && (scroller.current.scrollTop = scroller.current.scrollHeight)} />
                      </button>
                    )}
                    {message.body && <p className="whitespace-pre-line break-words">{message.body}</p>}
                    <p className={`mt-1 flex items-center justify-end gap-1 text-[10px] ${message.outgoing ? 'text-brand-100' : 'text-gray-400'}`}>
                      <time dateTime={message.created_at}>{messageTime(message.created_at)}</time>
                      <ReceiptTicks status={receipt} />
                      {message.id === lastOutgoingId && receipt && <span className="sr-only">{receipt}</span>}
                    </p>
                  </div>
                </li>
                {message.id === lastOutgoingId && receipt && (
                  <li className="-mt-1 pr-1 text-right text-[10px] text-gray-400" aria-hidden="true">
                    {{ sent: 'Sent', delivered: 'Delivered', read: 'Read' }[receipt]}
                  </li>
                )}
              </Fragment>
            );
          })}
        </ol>
      </div>

      <Composer conversationId={conversationId} onSent={sent} closedNote={isSupport && conversation.status === 'closed' ? (inbox === 'support' ? 'This request is resolved. Sending a message reopens it.' : 'This request is resolved. Replying keeps it closed until you reopen it.') : null} />

      {lightbox && (
        <div className="fixed inset-0 z-[1000000] flex items-center justify-center bg-black/80 p-4" role="dialog" aria-modal="true" aria-label="Photo" onClick={() => setLightbox(null)}>
          <img src={lightbox} alt="Photo attachment" className="max-h-full max-w-full rounded-lg object-contain" />
          <button type="button" className="absolute right-4 top-4 flex h-10 w-10 items-center justify-center rounded-full bg-white/15 text-white hover:bg-white/25" aria-label="Close photo">
            <AppIcon name="x" className="h-5 w-5" strokeWidth={2.2} />
          </button>
        </div>
      )}
    </div>
  );
}

/**
 * What the chat is about: the product or order it was opened from; for sellers, the customer's recent orders.
 */
function ContextBar({ conversation, inbox }) {
  const chips = [];

  if (conversation.product) {
    chips.push(
      <Link key="product" href={`/products/${conversation.product.slug}`} className="max-w-[14rem] truncate rounded-full bg-gray-100 px-2.5 py-1 text-[11px] font-medium text-gray-700 hover:bg-gray-200 dark:bg-white/5 dark:text-gray-300">
        Product: {conversation.product.name}
      </Link>,
    );
  }

  const orders = inbox === 'shop' ? conversation.related_orders ?? [] : conversation.order ? [conversation.order] : [];
  orders.forEach((order) => {
    const label = `Order ${order.reference} · ${order.status_label}`;
    chips.push(
      order.url ? (
        <Link key={`order-${order.id}`} href={order.url} className={`shrink-0 rounded-full px-2.5 py-1 text-[11px] font-medium hover:opacity-80 ${conversation.order?.id === order.id ? 'bg-brand-100 text-brand-700 dark:bg-brand-500/15 dark:text-brand-300' : 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300'}`}>
          {label}
        </Link>
      ) : (
        <span key={`order-${order.id}`} className="shrink-0 rounded-full bg-gray-100 px-2.5 py-1 text-[11px] font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">{label}</span>
      ),
    );
  });

  if (!chips.length) {
    return null;
  }

  return (
    <div className="no-scrollbar flex items-center gap-1.5 overflow-x-auto border-b border-gray-100 px-3 py-2 dark:border-gray-800" aria-label="Related products and orders">
      {inbox === 'shop' && orders.length > 0 && <span className="shrink-0 text-[11px] text-gray-500">Orders:</span>}
      {chips}
    </div>
  );
}

/**
 * Photo attachment state plus its "attach" button and preview thumbnail.
 */
function useImageAttachment(onError) {
  const [file, onChange] = useState(null);
  const input = useRef(null);
  const [preview, setPreview] = useState(null);

  useEffect(() => {
    if (!file) {
      setPreview(null);

      return undefined;
    }

    const url = URL.createObjectURL(file);
    setPreview(url);

    return () => URL.revokeObjectURL(url);
  }, [file]);

  const pick = (event) => {
    const chosen = event.target.files?.[0];
    event.target.value = '';
    const problem = validateImage(chosen);

    if (problem) {
      onError(problem);

      return;
    }

    onError(null);
    onChange(chosen ?? null);
  };

  return {
    file,
    setFile: onChange,
    button: (
      <>
        <input ref={input} type="file" accept="image/jpeg,image/png,image/webp,image/gif" className="hidden" onChange={pick} />
        <button type="button" onClick={() => input.current?.click()} className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 hover:text-brand-600 dark:hover:bg-white/5" aria-label="Attach a photo" title="Attach a photo">
          <AppIcon name="image" className="h-5 w-5" />
        </button>
      </>
    ),
    preview: preview ? (
      <div className="relative inline-block">
        <img src={preview} alt="Photo to send" className="h-16 w-16 rounded-lg object-cover" />
        <button type="button" onClick={() => onChange(null)} className="absolute -right-2 -top-2 flex h-6 w-6 items-center justify-center rounded-full bg-gray-800 text-white" aria-label="Remove photo">
          <AppIcon name="x" className="h-3.5 w-3.5" strokeWidth={2.4} />
        </button>
      </div>
    ) : null,
  };
}

function Composer({ conversationId, onSent, closedNote }) {
  const [body, setBody] = useState('');
  const [sending, setSending] = useState(false);
  const [error, setError] = useState(null);
  const textarea = useRef(null);
  const image = useImageAttachment(setError);
  const picker = image;

  // Grow with the text, up to ~5 lines.
  useLayoutEffect(() => {
    const element = textarea.current;

    if (element) {
      element.style.height = 'auto';
      element.style.height = `${Math.min(element.scrollHeight, 120)}px`;
    }
  }, [body]);

  const canSend = (body.trim() || image.file) && !sending;

  const submit = (event) => {
    event?.preventDefault();

    if (!canSend) {
      return;
    }

    const form = new FormData();

    if (body.trim()) {
      form.append('body', body.trim());
    }

    if (image.file) {
      form.append('image', image.file);
    }

    setSending(true);
    setError(null);
    chatApi
      .send(conversationId, form)
      .then((data) => {
        setBody('');
        image.setFile(null);
        onSent(data);
        textarea.current?.focus();
      })
      .catch((failure) => setError(errorMessage(failure, 'Message not sent. Try again.')))
      .finally(() => setSending(false));
  };

  return (
    <form onSubmit={submit} className="border-t border-gray-100 bg-white p-2.5 dark:border-gray-800 dark:bg-gray-900">
      {closedNote && <p className="mb-2 rounded-lg bg-gray-50 px-3 py-1.5 text-[11px] text-gray-500 dark:bg-white/5">{closedNote}</p>}
      {picker.preview && <div className="mb-2 px-1">{picker.preview}</div>}
      {error && <p className="mb-2 px-1 text-xs text-error-600 dark:text-error-400" role="alert">{error}</p>}
      <div className="flex items-end gap-1.5">
        {picker.button}
        <label className="min-w-0 flex-1">
          <span className="sr-only">Message</span>
          <textarea
            ref={textarea}
            rows={1}
            value={body}
            maxLength={2000}
            onChange={(event) => setBody(event.target.value)}
            onKeyDown={(event) => {
              if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
                submit(event);
              }
            }}
            placeholder="Type a message…"
            className="block max-h-[120px] min-h-10 w-full resize-none rounded-2xl border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-sm leading-5 text-gray-800 placeholder:text-gray-400 focus:border-brand-300 focus:bg-white focus:outline-hidden focus:ring-3 focus:ring-brand-500/10 dark:border-gray-800 dark:bg-white/[0.03] dark:text-white/90"
          />
        </label>
        <button type="submit" disabled={!canSend} className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-brand-500 text-white hover:bg-brand-600 disabled:cursor-not-allowed disabled:bg-gray-200 disabled:text-gray-400 dark:disabled:bg-white/10" aria-label="Send message">
          {sending ? <span className="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white" /> : <AppIcon name="send" className="h-4.5 w-4.5" strokeWidth={2} />}
        </button>
      </div>
    </form>
  );
}

function NewSupportRequest({ onCancel, onCreated }) {
  const [subject, setSubject] = useState('');
  const [body, setBody] = useState('');
  const [sending, setSending] = useState(false);
  const [error, setError] = useState(null);
  const image = useImageAttachment(setError);
  const picker = image;
  const topics = ['Orders & shipping', 'Payouts & balance', 'Products & listings', 'Account & shop', 'Report a problem'];

  const submit = (event) => {
    event.preventDefault();

    if (!subject.trim() || (!body.trim() && !image.file)) {
      setError('Add a subject and describe what you need help with.');

      return;
    }

    const form = new FormData();
    form.append('subject', subject.trim());
    form.append('body', body.trim());

    if (image.file) {
      form.append('image', image.file);
    }

    setSending(true);
    setError(null);
    chatApi
      .startSupport(form)
      .then(onCreated)
      .catch((failure) => setError(errorMessage(failure, 'Could not send your request.')))
      .finally(() => setSending(false));
  };

  return (
    <form onSubmit={submit} className="flex min-h-0 flex-1 flex-col overflow-y-auto p-4">
      <h3 className="text-base font-semibold text-gray-900 dark:text-white">Contact Onetap Support</h3>
      <p className="mt-1 text-xs text-gray-500">Ask a question, report a problem or request help. The admin team replies here.</p>

      <div className="mt-4 flex flex-wrap gap-1.5">
        {topics.map((topic) => (
          <button key={topic} type="button" onClick={() => setSubject(topic)} className={`rounded-full px-2.5 py-1 text-xs font-medium ${subject === topic ? 'bg-orange-500 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200 dark:bg-white/5 dark:text-gray-400'}`}>
            {topic}
          </button>
        ))}
      </div>

      <label className="mt-4 block text-sm font-medium text-gray-700 dark:text-gray-300">
        Subject
        <input value={subject} onChange={(event) => setSubject(event.target.value)} maxLength={150} required className="mt-1.5 h-10 w-full rounded-lg border border-gray-300 bg-transparent px-3 text-sm text-gray-800 focus:border-brand-300 focus:outline-hidden focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:text-white/90" />
      </label>

      <label className="mt-3 block text-sm font-medium text-gray-700 dark:text-gray-300">
        How can we help?
        <textarea value={body} onChange={(event) => setBody(event.target.value)} rows={5} maxLength={2000} className="mt-1.5 w-full rounded-lg border border-gray-300 bg-transparent px-3 py-2 text-sm text-gray-800 focus:border-brand-300 focus:outline-hidden focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:text-white/90" placeholder="Include order references or product names if it's about something specific." />
      </label>

      <div className="mt-2 flex items-center gap-3">
        {picker.button}
        <span className="text-xs text-gray-500">Attach a screenshot (optional, up to 5 MB)</span>
      </div>
      {picker.preview && <div className="mt-2">{picker.preview}</div>}
      {error && <p className="mt-3 text-xs text-error-600 dark:text-error-400" role="alert">{error}</p>}

      <div className="mt-5 flex gap-2">
        <button type="button" onClick={onCancel} className="h-10 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">Cancel</button>
        <button type="submit" disabled={sending} className="h-10 flex-1 rounded-lg bg-orange-500 text-sm font-medium text-white hover:bg-orange-600 disabled:opacity-60">{sending ? 'Sending…' : 'Send request'}</button>
      </div>
    </form>
  );
}
