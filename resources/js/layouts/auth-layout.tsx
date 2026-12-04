import AuthLayoutTemplate from '@/layouts/auth/auth-zen-layout';
import type { AuthLayoutProps } from '@/types';

export default function AuthLayout({
    title = '',
    accent = '',
    description = '',
    children,
}: AuthLayoutProps) {
    return (
        <AuthLayoutTemplate
            title={title}
            accent={accent}
            description={description}
        >
            {children}
        </AuthLayoutTemplate>
    );
}
