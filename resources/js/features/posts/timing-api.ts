import QueueSlotController from '@/actions/App/Http/Controllers/Channels/QueueSlotController';
import SeriesController from '@/actions/App/Http/Controllers/Posts/SeriesController';
import { request } from '@/features/posts/api';
import type {
    ChannelQueue,
    PostResponse,
    QueuePreview,
    QueueSlot,
    RepeatPostInput,
    RepeatPostResponse,
    SeriesResponse,
    UpdateSeriesInput,
} from '@/types';

/* Queue slots and repeating posts: the two ways of timing besides "now" and "at a time". */

export function getChannelQueue(
    workspace: string,
    channel: string,
    signal?: AbortSignal,
): Promise<ChannelQueue> {
    return request(
        QueueSlotController.show({ channel }),
        undefined,
        signal,
    );
}

/** Replace every slot of a channel. Posts already in its queue keep their time. */
export function saveChannelQueue(
    workspace: string,
    channel: string,
    slots: QueueSlot[],
): Promise<ChannelQueue> {
    return request(
        QueueSlotController.update({ channel }),
        { slots },
    );
}

/** The slot each channel would give a post added to its queue now. */
export function previewQueue(
    workspace: string,
    channels: string[] | null,
    signal?: AbortSignal,
): Promise<QueuePreview> {
    return request(
        QueueSlotController.preview(channels === null
                ? {}
                : { query: { channels: channels.join(',') } },
        ),
        undefined,
        signal,
    );
}

/** "Add to queue": each channel of the post takes its next free slot. */
export function queuePost(
    workspace: string,
    id: string,
): Promise<PostResponse> {
    return request(
        SeriesController.queue({ post: id }),
        {},
    );
}

/** Schedule the post and make it repeat. */
export function repeatPost(
    workspace: string,
    id: string,
    input: RepeatPostInput,
): Promise<RepeatPostResponse> {
    return request(
        SeriesController.store({ post: id }),
        input,
    );
}

/** Change a repeating post from now on. */
export function updateSeries(
    workspace: string,
    series: string,
    input: UpdateSeriesInput,
): Promise<SeriesResponse> {
    return request(
        SeriesController.update({ series }),
        input,
    );
}

/** Stop a repeating post: its future posts that have not gone out are deleted. */
export function stopSeries(
    workspace: string,
    series: string,
): Promise<SeriesResponse> {
    return request(
        SeriesController.destroy({ series }),
    );
}
