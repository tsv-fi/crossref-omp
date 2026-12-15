<?php

/**
 * @file plugins/generic/crossref/classes/tasks/CrossrefDepositTask.php
 *
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CrossrefDepositTask
 *
 * @brief Scheduled task that queues the deposit of the books whose DOIs are waiting to be
 *  registered, for every press that uses Crossref and has "Automatic deposit" switched on.
 *
 * OMP does not schedule the core DepositDois task, and its query for depositable DOIs
 * does not find the book of a chapter DOI, so the plugin finds the books itself.
 */

namespace APP\plugins\generic\crossref\classes\tasks;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\crossref\classes\jobs\CrossrefDepositSubmission;
use APP\plugins\generic\crossref\CrossrefPlugin;
use APP\submission\Submission;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PKP\context\Context;
use PKP\doi\Doi;
use PKP\scheduledTask\ScheduledTask;
use PKP\scheduledTask\ScheduledTaskHelper;

class CrossrefDepositTask extends ScheduledTask
{
    /** DOI statuses that are deposited: never deposited, failed, or changed since the deposit */
    public const DEPOSITABLE_STATUSES = [Doi::STATUS_UNREGISTERED, Doi::STATUS_ERROR, Doi::STATUS_STALE];

    /**
     * @copydoc ScheduledTask::getName()
     */
    public function getName(): string
    {
        // Make sure the plugin locale data is available, e.g. when run from the command line
        CrossrefPlugin::getBackgroundInstance();
        return __('plugins.generic.crossref.depositTask.name');
    }

    /**
     * @copydoc ScheduledTask::executeActions()
     */
    protected function executeActions(): bool
    {
        $plugin = CrossrefPlugin::getBackgroundInstance();
        if (!$plugin) {
            return true;
        }

        $contextDao = Application::getContextDAO();
        $contexts = $contextDao->getAll(true);
        while ($context = $contexts->next()) { /** @var Context $context */
            if (!static::isAutomaticDepositActive($plugin, $context)) {
                continue;
            }

            $dois = static::getDepositableDois($context);
            if ($dois->isEmpty()) {
                continue;
            }

            // Marked as submitted first, so that a book waiting in the queue is not queued again
            Repo::doi()->markSubmitted($dois->pluck('doi_id')->unique()->values()->all());
            $doiIdsBySubmission = $dois->groupBy('submission_id')
                ->map(fn ($rows) => $rows->pluck('doi_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
            $submissionIds = $doiIdsBySubmission->keys();
            foreach ($doiIdsBySubmission as $submissionId => $doiIds) {
                dispatch(new CrossrefDepositSubmission((int) $submissionId, $context->getId(), $doiIds));
            }

            $this->addExecutionLogEntry(
                $context->getPath() . ': ' . count($submissionIds) . ' books queued for deposit (' . $dois->count() . ' DOIs)',
                ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_NOTICE
            );
        }

        return true;
    }

    /**
     * Whether DOIs of the press are deposited automatically: Crossref is its registration agency,
     * "Automatic deposit" is on, and the plugin is enabled and configured for it.
     */
    public static function isAutomaticDepositActive(CrossrefPlugin $plugin, Context $context): bool
    {
        return $context->getData(Context::SETTING_CONFIGURED_REGISTRATION_AGENCY) === $plugin->getName()
            && $context->getData(Context::SETTING_DOI_AUTOMATIC_DEPOSIT)
            && $plugin->getEnabled($context->getId())
            && $plugin->isPluginConfigured($context);
    }

    /**
     * Get the DOIs waiting to be deposited, with their books, as rows of submission_id and doi_id.
     *
     * The book DOI and the chapter DOIs of the current version of published books, if that DOI
     * type is enabled for the press. Books that have a DOI already waiting in the queue (status
     * submitted) are left out. A book is always deposited with all its chapters, so a new or
     * changed chapter is deposited by depositing its book again.
     */
    public static function getDepositableDois(Context $context): \Illuminate\Support\Collection
    {
        $enabledTypes = $context->getData(Context::SETTING_ENABLED_DOI_TYPES) ?? [];
        $doiTypes = [
            Repo::doi()::TYPE_PUBLICATION => fn (string $status) => static::bookDois($context, $status),
            Repo::doi()::TYPE_CHAPTER => fn (string $status) => static::chapterDois($context, $status),
        ];

        $depositable = null;
        $waiting = null;
        foreach ($doiTypes as $type => $query) {
            if (!in_array($type, $enabledTypes)) {
                continue;
            }
            $depositable = $depositable ? $depositable->union($query('depositable')) : $query('depositable');
            $waiting = $waiting ? $waiting->union($query('submitted')) : $query('submitted');
        }
        if (!$depositable) {
            return collect();
        }

        $waitingSubmissionIds = $waiting->get()->pluck('submission_id')->unique()->all();
        return $depositable->get()
            ->reject(fn (\stdClass $row) => in_array($row->submission_id, $waitingSubmissionIds))
            ->values();
    }

    /**
     * Book DOIs of the current version of published books of the press
     *
     * @param string $status depositable|submitted
     */
    protected static function bookDois(Context $context, string $status): Builder
    {
        return static::currentPublishedVersions($context)
            ->join('dois as d', 'd.doi_id', '=', 'p.doi_id')
            ->whereIn('d.status', $status === 'submitted' ? [Doi::STATUS_SUBMITTED] : static::DEPOSITABLE_STATUSES)
            ->select('s.submission_id', 'd.doi_id');
    }

    /**
     * Chapter DOIs of the current version of published books of the press
     *
     * @param string $status depositable|submitted
     */
    protected static function chapterDois(Context $context, string $status): Builder
    {
        return static::currentPublishedVersions($context)
            ->join('submission_chapters as sc', 'sc.publication_id', '=', 'p.publication_id')
            ->join('dois as d', 'd.doi_id', '=', 'sc.doi_id')
            ->whereIn('d.status', $status === 'submitted' ? [Doi::STATUS_SUBMITTED] : static::DEPOSITABLE_STATUSES)
            ->select('s.submission_id', 'd.doi_id');
    }

    /**
     * Published books of the press, joined with their current version
     */
    protected static function currentPublishedVersions(Context $context): Builder
    {
        return DB::table('submissions as s')
            ->join('publications as p', 'p.publication_id', '=', 's.current_publication_id')
            ->where('s.context_id', '=', $context->getId())
            ->where('s.status', '=', Submission::STATUS_PUBLISHED)
            ->where('p.status', '=', Submission::STATUS_PUBLISHED);
    }
}
