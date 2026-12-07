import { useCallback, useMemo } from 'react';
import { Head, router } from '@inertiajs/react';
import ChatPanel from '../../../Components/chat/ChatPanel';
import { PageHeader } from '../../../Components/ui';
import AdminLayout from '../../../Layouts/AdminLayout';

/**
 * Seller Support: sellers' questions and problem reports to the admin team. Any admin can answer;
 * sellers see replies as "Onetap Support". Customer ↔ seller chats are not shown here.
 */
export default function SupportIndex({ initialConversation }) {
  const target = useMemo(() => (initialConversation ? { conversationId: initialConversation } : null), [initialConversation]);
  const refreshBadges = useCallback(() => router.reload({ only: ['adminCounts'], preserveState: true, preserveScroll: true }), []);

  return (
    <AdminLayout>
      <Head title="Seller Support" />
      <PageHeader title="Seller Support" description="Answer sellers' questions, follow up on reported problems and mark requests resolved." />
      <div className="h-[calc(100vh-15rem)] min-h-[480px]">
        <ChatPanel inbox="admin" layout="page" target={target} onActivity={refreshBadges} />
      </div>
    </AdminLayout>
  );
}
