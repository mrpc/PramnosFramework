<?php

declare(strict_types=1);

namespace Pramnos\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Pramnos\Console\Commands\Init;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * `init` offers licensing as a choice, off unless asked for, and only with `authserver`.
 *
 * Off by default because only a server that sells applications to organisations needs it.
 * Only with `authserver`, because a licence narrows what an organisation's roles grant in the
 * applications that server serves.
 */
#[CoversClass(Init::class)]
class InitLicensingTest extends TestCase
{
    /**
     * Answer the feature questions, one line per question asked.
     *
     * @return array{0: list<string>, 1: string} The enabled features and what was printed
     */
    private function ask(string $answers): array
    {
        $command = new Init();
        $input   = new ArrayInput([], $command->getDefinition());
        $stream  = fopen('php://memory', 'r+');
        fwrite($stream, $answers);
        rewind($stream);
        $input->setStream($stream);
        $output = new BufferedOutput();

        $enabled = (new \ReflectionMethod(Init::class, 'askFeatures'))
            ->invoke($command, $input, $output, new QuestionHelper());

        return [$enabled, $output->fetch()];
    }

    /**
     * With authserver, the question is asked after the groups one, and Enter leaves it off.
     */
    public function testEnterLeavesLicensingOff(): void
    {
        // Act — Enter for the five features, for groups and for licensing.
        [$enabled, $printed] = $this->ask(str_repeat("\n", 7));

        // Assert
        $this->assertStringContainsString('[licensing]? [y/N]', $printed);
        $this->assertNotContains('licensing', $enabled);
    }

    /**
     * Answering yes enables it.
     */
    public function testYesEnablesLicensing(): void
    {
        // Act — the five features, no to groups, yes to licensing.
        [$enabled] = $this->ask(str_repeat("\n", 5) . "n\ny\n");

        // Assert
        $this->assertContains('licensing', $enabled);
        $this->assertNotContains('usergroups', $enabled);
    }

    /**
     * Without authserver the question is not asked at all.
     */
    public function testWithoutTheAuthserverTheQuestionIsNotAsked(): void
    {
        // Act — yes to auth, no to authserver, yes to the rest, no to groups.
        [$enabled, $printed] = $this->ask("\nn\n\n\n\nn\n");

        // Assert
        $this->assertStringNotContainsString('licensing', $printed);
        $this->assertNotContains('licensing', $enabled);
    }
}
