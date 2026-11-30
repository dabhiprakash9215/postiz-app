import { Outlet } from 'react-router-dom';
import { LayoutComponent } from '@gitroom/frontend/components/new-layout/layout.component';

export default function DashboardLayout() {
  return (
    <LayoutComponent>
      <Outlet />
    </LayoutComponent>
  );
}
