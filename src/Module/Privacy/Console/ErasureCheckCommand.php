<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\ErasureAdministrationInterface;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Value\Identity;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'calendify:erasure:check', description: 'After a restore, list logged account UUIDs present again; optionally deactivate or erase one')]
final class ErasureCheckCommand extends Command
{
    public function __construct(
        private readonly InstallationInterface $installation,
        private readonly ErasureAdministrationInterface $erasure,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('administrator', null, InputOption::VALUE_REQUIRED, 'Current global administrator UUID');
        $this->addOption(
            'account',
            null,
            InputOption::VALUE_REQUIRED,
            'Choose one logged UUID for the requested action',
        );
        $this->addOption(
            'deactivate',
            null,
            InputOption::VALUE_NONE,
            'Disable selected account using ordinary account policy',
        );
        $this->addOption(
            'erase',
            null,
            InputOption::VALUE_NONE,
            'Erase selected account using ordinary four-rule erasure',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            [$deactivate, $erase, $selected, $administrator] = $this->options($input);
            $exit = self::SUCCESS;
            $actor = $this->installation->existingAdministrator(Identity::fromString($administrator));
            if ($deactivate) {
                $this->erasure->deactivate($actor, Identity::fromString((string) $selected));
                $result = ['deactivated' => $selected];
            } elseif ($erase) {
                $status = $this->erasure->erase($actor, Identity::fromString((string) $selected));
                $exit = false === $status->logRecorded ? self::FAILURE : self::SUCCESS;
                $result = [
                    'erased' => $selected,
                    'cleanupPending' => $status->cleanupPending,
                    'logRecorded' => $status->logRecorded,
                ];
            } else {
                $result = ['accounts' => $this->erasure->check($actor)];
            }
            $output->writeln(json_encode($result, \JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return $exit;
        } catch (InvalidArgumentException) {
            $output->writeln('{"code":"erasure.invalid_input"}');

            return self::INVALID;
        } catch (Throwable) {
            $output->writeln('{"code":"erasure.check_failed"}');

            return self::FAILURE;
        }
    }

    /** Validate mutually exclusive actions and their required target before invoking Core.
     * @return array{bool,bool,?string,string}
     */
    private function options(InputInterface $input): array
    {
        $deactivate = (bool) $input->getOption('deactivate');
        $erase = (bool) $input->getOption('erase');
        $selected = $input->getOption('account');
        $administrator = $input->getOption('administrator');
        if (!\is_string($administrator) || ($deactivate && $erase)
            || (($deactivate || $erase) !== \is_string(
                $selected,
            ))) {
            throw new InvalidInput();
        }

        return [$deactivate, $erase, $selected, $administrator];
    }
}
