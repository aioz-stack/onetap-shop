import { useCallback, useMemo } from 'react';
import { Head, router } from '@inertiajs/react';
import ChatPanel from '../../../Components/chat/ChatPanel';
import { PageHeader } from '../../../Components/ui';
import SellerLayout from '../../../Layouts/SellerLayout';
import { openChat } from '../../../lib/chat';

/**
 * Seller Center → Chat: every customer conversation, with the customer's orders alongside.
 * Support conversations with the admin team stay in the separate Customer Service chat.
 */
export default function Inbox({ active }) {
  const target = useMemo(() => (active?.id ? { conversationId: active.id } : null), [active?.id]);
  const refreshBadges = useCallback(() => router.reload({ only: ['sellerCounts'], preserveState: true, preserveScroll: true }), []);

  return (
    <SellerLayout>
      <Head title="Customer Chats" />
      <PageHeader
        title="Customer Chats"
        description="Answer shoppers' questions about your products and orders."
        actions={
          <button type="button" onClick={() => openChat({ inbox: 'support' })} className="rounded-lg border border-orange-300 px-3 py-2 text-sm font-medium text-orange-700 hover:bg-orange-50 dark:border-orange-500/40 dark:text-orange-300 dark:hover:bg-orange-500/10">
            Contact Onetap Support
          </button>
        }
      />
      <div className="h-[calc(100vh-15rem)] min-h-[480px]">
        <ChatPanel inbox="shop" layout="page" target={target} onActivity={refreshBadges} />
      </div>
    </SellerLayout>
  );
}
