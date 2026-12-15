<?php

/**
 * @file plugins/generic/crossref/classes/jobs/CrossrefDepositSubmission.php
 *
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CrossrefDepositSubmission
 *
 * @brief Queued job that deposits one book (with its chapters) to Crossref, for the automatic deposit.
 *
 * The book goes through the same steps as a manual deposit on the DOI page:
 * CrossrefPlugin::depositSubmissions() sets the DOIs registered, or to error with the reason.
 * If the job itself fails, failed() sets the DOIs that are still marked submitted to error,
 * so that they are not left waiting and are deposited again by the next run of the task.
 */

namespace APP\plugins\generic\crossref\classes\jobs;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\crossref\classes\tasks\CrossrefDepositTask;
use APP\plugins\generic\crossref\CrossrefPlugin;
use PKP\doi\Doi;
use PKP\jobs\BaseJob;
use Throwable;

class CrossrefDepositSubmission extends BaseJob
{
    /** No retry: a retry could send the deposit twice, and the next run of the task deposits it again */
    public $tries = 1;

    /** Schema validation and the deposit request of a large book can take longer than the default */
    public int $timeout = 300;

    /**
     * Only the IDs are stored in the queue: the objects are loaded when the job runs
     *
     * @param int[] $doiIds The DOIs the task marked submitted for this book
     */
    public function __construct(protected int $submissionId, protected int $contextId, protected array $doiIds = [])
    {
        parent::__construct();
    }

    /**
     * Execute the job
     */
    public function handle(): void
    {
        $plugin = CrossrefPlugin::getBackgroundInstance();
        $context = Application::getContextDAO()->getById($this->contextId);
        $submission = Repo::submission()->get($this->submissionId);

        if (!$plugin || !$context || !$submission || $submission->getData('contextId') != $this->contextId) {
            // Nothing to deposit, e.g. the book was deleted after it was queued
            if ($plugin && $context) {
                $this->setWaitingDoisToError(__('plugins.generic.crossref.depositTask.notDeposited'));
            }
            return;
        }

        if (!CrossrefDepositTask::isAutomaticDepositActive($plugin, $context)) {
            // The press settings changed after the book was queued
            $this->setWaitingDoisToError(__('plugins.generic.crossref.depositTask.notDeposited'));
            return;
        }

        // Sets the DOIs registered, or to error with the reason, as a manual deposit does
        $plugin->depositSubmissions([$submission], $context);
    }

    /**
     * The job failed (an exception or a timeout): set the DOIs that are still marked submitted to error
     */
    public function failed(?Throwable $exception = null): void
    {
        error_log('Crossref automatic deposit of submission ' . $this->submissionId . ' failed: ' . $exception?->getMessage());
        // Does not depend on the plugin: if the plugin could not be loaded, the DOIs still get the error status
        $this->setWaitingDoisToError(__('plugins.generic.crossref.depositTask.failed', ['message' => $exception?->getMessage() ?? '']));
    }

    /**
     * Set the DOIs this job was queued for that are still marked submitted to error, with a message.
     * Uses the stored DOI IDs: the book may have been deleted, and its DOIs cannot be found through it.
     *
     * The status is set even when the plugin cannot be loaded (the message is then left out): a queue
     * worker started before a plugin update still has the old plugin class in memory, and DOIs left
     * submitted would never be queued again.
     */
    protected function setWaitingDoisToError(string $message): void
    {
        try {
            $messageKey = CrossrefPlugin::getBackgroundInstance()?->getErrorMessageKey();
        } catch (Throwable $e) {
            error_log('Crossref automatic deposit: the plugin could not be loaded, the error message is not saved: ' . $e->getMessage());
            $messageKey = null;
        }
        foreach ($this->doiIds as $doiId) {
            $doi = Repo::doi()->get((int) $doiId);
            if ($doi && $doi->getData('status') == Doi::STATUS_SUBMITTED) {
                Repo::doi()->edit($doi, array_filter([
                    'status' => Doi::STATUS_ERROR,
                    $messageKey => $message,
                ], fn ($key) => $key !== '', ARRAY_FILTER_USE_KEY));
            }
        }
    }
}
