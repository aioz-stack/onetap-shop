import { hubNav } from '../lib/navigation';
import PanelLayout from './PanelLayout';

export default function HubLayout({ children }) {
  return (
    <PanelLayout nav={hubNav} panelLabel="Sorting Facility" homeHref="/hub">
      {children}
    </PanelLayout>
  );
}
