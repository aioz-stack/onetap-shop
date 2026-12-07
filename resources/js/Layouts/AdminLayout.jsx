import { usePage } from '@inertiajs/react';
import ChatDock from '../Components/chat/ChatDock';
import { adminNav } from '../lib/navigation';
import PanelLayout from './PanelLayout';

export default function AdminLayout({ children }) {
  const { adminCounts } = usePage().props;

  return (
    <PanelLayout nav={adminNav} panelLabel="Admin Panel" homeHref="/admin" dock={<ChatDock inboxes={['admin']} initialCounts={{ admin: adminCounts?.support ?? 0 }} sharedProp="adminCounts" />}>
      {children}
    </PanelLayout>
  );
}
