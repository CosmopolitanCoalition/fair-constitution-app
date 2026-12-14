<?php

namespace App\Services\Media\Worker;

/**
 * Lane raw-recording (W-0635). A kind of job that queues the next job of a plan when it is done.
 *
 * The worker calls afterDone() once, after the last step of the job is committed and its files
 * are items of the project. So the next job can read those items. An error here is reported and
 * does not change the finished job.
 */
interface MediaJobFollowUp
{
    /** $job is the job row as it was when its last step began. */
    public function afterDone(object $job): void;
}
