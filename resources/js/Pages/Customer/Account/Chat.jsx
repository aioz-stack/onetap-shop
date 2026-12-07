import { useCallback, useMemo } from 'react';
import { Head, router } from '@inertiajs/react';
import ChatPanel from '../../../Components/chat/ChatPanel';
import AccountLayout from '../../../Layouts/AccountLayout';

/**
 * My Account → Chat: the full-page view of the customer's chats with sellers (same client as the floating chat).
 */
export default function Chat({ active }) {
  const target = useMemo(() => (active?.id ? { conversationId: active.id } : null), [active?.id]);
  const refreshBadges = useCallback(() => router.reload({ only: ['counts'], preserveState: true, preserveScroll: true }), []);

  return (
    <AccountLayout title="Chat">
      <Head title="Chat" />
      <div className="h-[72vh] min-h-[480px]">
        <ChatPanel inbox="customer" layout="page" target={target} onActivity={refreshBadges} />
      </div>
    </AccountLayout>
  );
}
