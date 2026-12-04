import { InfoIcon } from 'lucide-react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import type { TeamInvitationContext } from '@/types';

type Props = {
    invitation: TeamInvitationContext;
    action: 'Log in' | 'Register';
};

export default function TeamInvitationAlert({ invitation, action }: Props) {
    return (
        <Alert
            data-test="team-invitation-alert"
            className="rounded-2xl border-channels/35 bg-channels/10 px-4 py-3.5 text-[15px] text-foreground [&>svg]:text-channels"
        >
            <InfoIcon />
            <AlertDescription className="text-[15px] text-foreground">
                {action} to join the "{invitation.teamName}" workspace.
            </AlertDescription>
        </Alert>
    );
}
