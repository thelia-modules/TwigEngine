<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace TwigEngine\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Thelia\Mailer\LegacyMessagePlaceholders;
use Thelia\Model\MessageI18nQuery;
use Thelia\Model\MessageQuery;
use TwigEngine\Template\Security\InlineTemplateSandbox;

/**
 * Lists the messages stored in database the shop would fail to send, because their text uses
 * something InlineTemplatePolicy does not allow or is not valid Twig.
 */
#[AsCommand(name: 'mail:check-messages', description: 'List the stored mail messages that use a Twig tag, filter or function they are not allowed to')]
final class CheckMessagesCommand extends Command
{
    public function __construct(
        private readonly InlineTemplateSandbox $sandbox,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            The <info>%command.name%</info> command compiles the subject and the bodies of every message stored in database,
            in every language, and lists the ones the shop refuses to render. Nothing is sent and nothing is changed.

            It exits with 0 when every message passes and 1 otherwise.

            The messages are compiled, not rendered: a refusal that depends on the data, such as a protected setting,
            an object or a loop a message may not read, only shows in the preview of the message or when it is sent.

            To allow more functions, see the Readme of the TwigEngine module.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $style = new SymfonyStyle($input, $output);
        $rows = [];
        $checked = 0;

        foreach (MessageQuery::create()->orderByName()->find() as $message) {
            foreach (MessageI18nQuery::create()->filterById($message->getId())->orderByLocale()->find() as $translation) {
                $texts = [
                    'subject' => $translation->getSubject(),
                    $this->bodyLabel('HTML body', $message->getHtmlTemplateFileName()) => $translation->getHtmlMessage(),
                    $this->bodyLabel('text body', $message->getTextTemplateFileName()) => $translation->getTextMessage(),
                ];

                foreach ($texts as $label => $text) {
                    foreach ($this->sandbox->refusalsOf(LegacyMessagePlaceholders::interpolate($text)) as $refusal) {
                        $rows[] = [$message->getName(), $translation->getLocale(), $label, $refusal];
                    }
                }

                ++$checked;
            }
        }

        if ([] === $rows) {
            $style->success(\sprintf('%d message translations checked, none is refused.', $checked));

            return Command::SUCCESS;
        }

        $style->table(['Message', 'Language', 'Text', 'Refused'], $rows);
        $style->error(\sprintf('%d message translations checked, %d refusals.', $checked, \count($rows)));

        return Command::FAILURE;
    }

    /**
     * A stored body is only sent when the message names no template file, or one the theme lacks.
     */
    private function bodyLabel(string $label, ?string $templateFileName): string
    {
        return '' === (string) $templateFileName ? $label : \sprintf('%s (unused while the theme has %s)', $label, $templateFileName);
    }
}
