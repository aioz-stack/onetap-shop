import { usePage } from '@inertiajs/react';
import ChatDock from '../Components/chat/ChatDock';
import { sellerNav } from '../lib/navigation';
import PanelLayout from './PanelLayout';

export default function SellerLayout({ children }) {
  const { sellerCounts } = usePage().props;

  return (
    <PanelLayout
      nav={sellerNav}
      panelLabel="Seller Center"
      homeHref="/seller"
      dock={<ChatDock inboxes={['shop', 'support']} initialCounts={{ shop: sellerCounts?.messages ?? 0, support: sellerCounts?.support ?? 0 }} sharedProp="sellerCounts" />}
    >
      {children}
    </PanelLayout>
  );
}
