<?php

declare(strict_types=1);

namespace KramKit\EmailTemplates\Console;

use KramKit\EmailTemplates\Model\Migration\Importer;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ImportTemplatesCommand extends Command
{
    public function __construct(
        private readonly Importer $importer,
        private readonly StoreManagerInterface $stores,
        private readonly ?State $state = null
    ) {
        parent::__construct('kramkit:email:import');
    }

    protected function configure(): void
    {
        $this->setDescription('Preview or import legacy email templates as KramKit drafts.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Destination store view code or ID.')
            ->addOption('template-id', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Legacy template ID. Repeat to select more than one.')
            ->addOption('archive', null, InputOption::VALUE_REQUIRED, 'Path to a legacy ZIP export.')
            ->addOption('archive-key', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Select an archive record using its reported key. Repeat to select more than one.')
            ->addOption('origin', null, InputOption::VALUE_REQUIRED, 'Stable name for the source installation when migrating ZIPs.')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Destination event key for explicitly selected templates.')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Save drafts and copy validated attachments.')
            ->addOption('verify', null, InputOption::VALUE_NONE, 'Read-only conversion and synthetic render audit; fail when review warnings remain.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report without saving. This is the default.')
            ->addOption('refresh', null, InputOption::VALUE_NONE, 'Update a previous import only if its draft has never been edited or published.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('verify') && $this->state !== null) {
            return $this->state->emulateAreaCode(Area::AREA_FRONTEND, fn () => $this->audit($input, $output));
        }
        return $this->audit($input, $output);
    }

    private function audit(InputInterface $input, OutputInterface $output): int
    {
        $apply = $input->getOption('apply');
        $refresh = $input->getOption('refresh');
        $verify = (bool) $input->getOption('verify');
        $store = (string) $input->getOption('store');
        $source = (string) $input->getOption('source');
        $ids = $input->getOption('template-id');
        $archive = (string) $input->getOption('archive');
        $keys = $input->getOption('archive-key');
        $origin = (string) $input->getOption('origin');
        if (
            $store === '' || ($apply && $input->getOption('dry-run')) || ($verify && ($apply || $refresh))
            || ($archive !== '' && $ids !== []) || ($archive === '' && ($keys !== [] || $origin !== ''))
            || ($source !== '' && $ids === [] && $keys === [])
            || array_filter($ids, static fn (string $id): bool => !ctype_digit($id) || (int) $id < 1 || (int) $id > 4294967295)
            || array_filter($keys, static fn (string $key): bool => !preg_match('/\A[a-f0-9]{64}\z/', $key))
        ) {
            $output->writeln('Choose --store. Select records using --template-id for database rows or --archive-key for a ZIP.');
            $output->writeln('Use --source with selected records. Choose only one of --apply or --dry-run.');
            $output->writeln('--verify cannot be combined with --apply or --refresh.');
            return self::INVALID;
        }

        try {
            $storeId = (int) $this->stores->getStore(ctype_digit($store) ? (int) $store : $store)->getId();
            if ($storeId === 0) {
                throw new LocalizedException(__('Choose an existing storefront store view.'));
            }
            $candidates = $archive === '' && $ids === [] ? $this->importer->scan($storeId) : [];
            $import = $archive !== '' ? $this->importer->archiveScan($archive, $storeId, $origin) : null;
        } catch (LocalizedException $exception) {
            $output->writeln(OutputFormatter::escape($exception->getMessage()));
            return self::INVALID;
        }

        if ($import !== null) {
            return $this->archiveResults($output, $apply, $refresh, $verify, $archive, $origin, $storeId, $source, $keys, $import);
        }
        if ($ids === []) {
            $ids = array_column($candidates, 'id');
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $output->writeln($verify ? 'Read-only verification with synthetic event data. No drafts or files will be written.'
            : ($apply ? 'Saving unpublished drafts.' : 'Dry run. No drafts or files will be written.'));
        if (!$ids) {
            $output->writeln('No legacy templates were detected. Use --template-id to select a template directly.');
            return $verify ? self::FAILURE : self::SUCCESS;
        }

        $failed = 0;
        foreach ($ids as $id) {
            try {
                $result = $verify ? $this->importer->verify($id, $storeId, $source)
                    : ($apply ? $this->importer->import($id, $storeId, $source, 0, $refresh)
                        : $this->importer->plan($id, $storeId, $source, $refresh));
                if ($verify && $result['status'] !== 'verified') {
                    $failed++;
                }
                $output->writeln(sprintf(
                    'Template %d  %s  %s  draft %s  images %d  attachments %d',
                    $id,
                    OutputFormatter::escape($result['source']),
                    $result['status'],
                    $result['id'] ?: '-',
                    $result['images'],
                    $result['attachments']
                ));
                foreach ($result['warnings'] as $warning) {
                    $output->writeln('  ' . OutputFormatter::escape($warning));
                }
            } catch (\Throwable $exception) {
                if (!$verify && !$exception instanceof LocalizedException) {
                    throw $exception;
                }
                $message = $verify
                    ? 'Verification failed. Review the selected record, event mapping and source assets in Email Studio.'
                    : $exception->getMessage();
                $output->writeln(sprintf('Template %d  %s', $id, OutputFormatter::escape($message)));
                $failed++;
            }
        }
        $output->writeln(sprintf($verify ? 'Reviewed %d template(s). %d failed or need review.'
            : 'Reviewed %d template(s). %d could not be processed.', count($ids), $failed));
        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function archiveResults(
        OutputInterface $output, bool $apply, bool $refresh, bool $verify, string $archive, string $origin, int $storeId,
        string $source, array $keys, array $import
    ): int {
        $output->writeln($verify ? 'Read-only verification with synthetic event data. No drafts or files will be written.'
            : ($apply ? 'Saving unpublished drafts.' : 'Dry run. No drafts or files will be written.'));
        foreach ($import['warnings'] as $warning) {
            $output->writeln('  ' . OutputFormatter::escape($warning));
        }
        $records = array_column($import['items'], null, 'key');
        $keys = $keys === [] ? array_keys($records) : array_values(array_unique($keys));
        $digest = $import['digest'];
        $failed = 0;
        foreach ($keys as $key) {
            $record = $records[$key] ?? null;
            if ($record === null) {
                $output->writeln('No archive record matches key ' . $key);
                $failed++;
                continue;
            }
            $output->writeln(sprintf('Template %s  key %s', OutputFormatter::escape($record['name']), $key));
            try {
                $result = $verify ? $this->importer->archiveVerify($archive, $digest, $key, $storeId, $source, $origin)
                    : ($apply
                        ? $this->importer->archiveImport($archive, $digest, $key, $storeId, $source, 0, $refresh, $origin)
                        : $this->importer->archivePlan($archive, $digest, $key, $storeId, $source, $refresh, $origin));
                if ($verify && $result['status'] !== 'verified') {
                    $failed++;
                }
                $output->writeln(sprintf(
                    '  %s  %s  draft %s  images %d  attachments %d',
                    OutputFormatter::escape($result['source']),
                    $result['status'],
                    $result['id'] ?: '-',
                    $result['images'],
                    $result['attachments']
                ));
                foreach (array_diff($result['warnings'], $import['warnings']) as $warning) {
                    $output->writeln('  ' . OutputFormatter::escape($warning));
                }
            } catch (\Throwable $exception) {
                if (!$verify && !$exception instanceof LocalizedException) {
                    throw $exception;
                }
                $message = $verify
                    ? 'Verification failed. Review the selected record, event mapping and source assets in Email Studio.'
                    : $exception->getMessage();
                $output->writeln('  ' . OutputFormatter::escape($message));
                $failed++;
            }
        }
        $output->writeln(sprintf($verify ? 'Reviewed %d template(s). %d failed or need review.'
            : 'Reviewed %d template(s). %d could not be processed.', count($keys), $failed));
        return ($failed || ($verify && (!$keys || $import['warnings']))) ? self::FAILURE : self::SUCCESS;
    }
}
