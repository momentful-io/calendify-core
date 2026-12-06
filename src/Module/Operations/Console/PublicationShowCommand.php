<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Console;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'calendify:publication:show', description: 'Read public publication metadata through Core, including with HTTP disabled')]
final class PublicationShowCommand extends Command
{
    public function __construct(private readonly CalendifyApi $api)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'Canonical public publication UUID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = $input->getArgument('id');
        if (!\is_string($id)) {
            throw new InvalidInput('identity.invalid');
        }
        $view = $this->api->find(null, Identity::fromString($id));
        if (null === $view) {
            $output->writeln('{"code":"resource.not_found"}');

            return self::FAILURE;
        }
        $output->writeln(
            json_encode(
                [
                    'id' => (string) $view->id,
                    'version' => $view->version,
                    'type' => $view->type,
                    'title' => $view->title,
                ],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
            ),
        );

        return self::SUCCESS;
    }
}
