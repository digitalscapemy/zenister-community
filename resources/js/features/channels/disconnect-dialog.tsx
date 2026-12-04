import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import ChannelController from '@/actions/App/Http/Controllers/Channels/ChannelController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { FieldError, ZenInput } from '@/components/zen/form';
import { Label } from '@/components/ui/label';
import { platformName } from '@/components/zen/platform-icon';
import type { Channel } from '@/types';

type Props = {
    /** The channel to disconnect; `null` closes the dialog. */
    channel: Channel | null;
    workspace: string;
    onClose: () => void;
};

/** Disconnecting needs the channel's name typed out, so it never happens by accident. */
export function DisconnectDialog({ channel, workspace, onClose }: Props) {
    return (
        <Dialog
            open={channel !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogContent>
                {channel && (
                    <DisconnectBody
                        key={channel.id}
                        channel={channel}
                        workspace={workspace}
                        onClose={onClose}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

function DisconnectBody({
    channel,
    workspace: _workspace,
    onClose,
}: Props & { channel: Channel }) {
    const form = useForm({ name: '' });
    const matches = form.data.name.trim() === channel.name;

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.delete(
            ChannelController.destroy({
                channel: channel.id,
            }).url,
            { preserveScroll: true, onSuccess: onClose },
        );
    };

    return (
        <form onSubmit={submit} className="grid gap-6">
            <DialogHeader>
                <DialogTitle>Disconnect this channel?</DialogTitle>
                <DialogDescription>
                    Zenister forgets its access to{' '}
                    <strong className="text-foreground">{channel.name}</strong>{' '}
                    on {platformName(channel.platform)} and stops posting there.
                    Everything already published stays where it is, and you can
                    connect the channel again later.
                </DialogDescription>
            </DialogHeader>

            <div className="grid gap-2">
                <Label htmlFor="disconnect-name" className="text-[15px]">
                    Type &quot;{channel.name}&quot; to confirm
                </Label>
                <ZenInput
                    id="disconnect-name"
                    name="name"
                    data-test="disconnect-name"
                    value={form.data.name}
                    onChange={(event) =>
                        form.setData('name', event.target.value)
                    }
                    placeholder="Channel name"
                    autoComplete="off"
                    aria-invalid={Boolean(form.errors.name)}
                />
                <FieldError message={form.errors.name} />
            </div>

            <DialogFooter>
                <DialogClose asChild>
                    <Button type="button" variant="secondary">
                        Keep channel
                    </Button>
                </DialogClose>
                <Button
                    type="submit"
                    variant="destructive"
                    data-test="disconnect-confirm"
                    disabled={!matches || form.processing}
                >
                    Disconnect
                </Button>
            </DialogFooter>
        </form>
    );
}
