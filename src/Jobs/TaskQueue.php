<?php

namespace Elcreator\aFina\Jobs;

/**
 * Background work for the kernel and its consumers. A job is a registered handler type with a
 * validated payload, never a class or callable supplied by the caller.
 */
interface TaskQueue
{
    /**
     * Queues a job, or folds it into the unfinished job of the same scope and deduplication key:
     * a not yet started job takes the newer payload; a running or retrying one records it as the
     * pending generation, which runs once more after the current one settles. With JobRequest::$bringForward the retry
     * it waits for also comes sooner.
     *
     * @throws JobException for an unregistered type, an unsupported schema version or an invalid payload
     */
    public function enqueue(JobRequest $request): JobId;

    /**
     * Cancels a job that has not started, or asks a running one to stop. Pending hints known at
     * that moment are dropped; a settled job is left as it is.
     *
     * @throws JobException when the job does not exist
     */
    public function requestCancel(JobId $id): void;

    /** @throws JobException when the job does not exist */
    public function status(JobId $id): JobStatus;
}
