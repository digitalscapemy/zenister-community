import AppRailLayout from '@/layouts/app/app-rail-layout';
import type { AppLayoutProps } from '@/types';

export default function AppLayout({ children }: AppLayoutProps) {
    return <AppRailLayout>{children}</AppRailLayout>;
}
