import { Outlet } from 'react-router-dom';
import { LayoutComponent } from '@/components/new-layout/layout.component';

export default function DashboardLayout() {
  return (
    <LayoutComponent>
      <Outlet />
    </LayoutComponent>
  );
}
