<?php
declare(strict_types=1);

namespace Documents\Test\TestCase\Mcp;

use App\Mcp\McpContext;
use Documents\Lib\MailFetch;
use Documents\Mcp\MailboxTools;
use PHPUnit\Framework\TestCase;
use Zend_Mail_Protocol_Imap;

class MailboxToolsTest extends TestCase
{
    private MailboxTools $tools;

    protected function setUp(): void
    {
        new MailFetch([]);
        $this->tools = new class extends MailboxTools {
            public function search(Zend_Mail_Protocol_Imap $imap, string $name, array $box, array $args): array
            {
                return parent::search($imap, $name, $box, $args);
            }

            public function read(Zend_Mail_Protocol_Imap $imap, int $uid): array
            {
                return parent::read($imap, $uid);
            }
        };
    }

    public function testSearchUsesUidsAndDecodedHeaders(): void
    {
        $imap = $this->getMockBuilder(Zend_Mail_Protocol_Imap::class)
            ->disableOriginalConstructor()->onlyMethods(['search', 'fetch', 'logout'])->getMock();
        $imap->expects(self::once())->method('search')
            ->with(['CHARSET', 'UTF-8', 'TEXT', '"sklic"', 'SINCE', '01-Dec-2026'], true)
            ->willReturn(['4', '19']);
        $imap->expects(self::once())->method('fetch')
            ->with(['UID', 'FLAGS', 'RFC822.SIZE', 'RFC822.HEADER'], ['19'], null, true)
            ->willReturn([2 => [
                'UID' => '19', 'FLAGS' => [], 'RFC822.SIZE' => '170',
                'RFC822.HEADER' => "Subject: =?UTF-8?Q?Sklic_sestanka?=\r\n\r\n",
            ]]);
        $result = $this->tools->search($imap, 'INBOX', ['uidvalidity' => 42], [
            'query' => 'sklic', 'since' => '2026-12-01', 'limit' => 1,
        ]);
        self::assertSame(19, $result['next_before_uid']);
        self::assertSame('Sklic sestanka', $result['messages'][0]['subject']);
        self::assertArrayHasKey('error', $this->tools->search($imap, 'INBOX', [], ['query' => "x\r\nLOGOUT"]));
    }

    public function testCalendarWithoutFilename(): void
    {
        $raw = "Subject: Sklic\r\nContent-Type: text/calendar; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . base64_encode("BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nLOCATION:Ljubl\r\n jana\r\nEND:VEVENT\r\nEND:VCALENDAR");
        $imap = $this->createMock(Zend_Mail_Protocol_Imap::class);
        $imap->expects(self::exactly(2))->method('fetch')->willReturnMap([
            ['RFC822.SIZE', 9, null, true, strlen($raw)],
            ['BODY.PEEK[]', 9, null, true, $raw],
        ]);
        self::assertStringContainsString('LOCATION:Ljubljana', $this->tools->read($imap, 9)['calendar']);
    }

    public function testFlagPreviewDoesNotConnect(): void
    {
        $context = $this->createMock(McpContext::class);
        $context->expects(self::once())->method('requireWrite');
        $context->expects(self::never())->method('user');
        $tool = $this->tools->definitions()[3];
        $preview = $tool->run(['folder' => 'INBOX', 'uid' => 9, 'uidvalidity' => 1, 'action' => 'star'], $context);
        self::assertTrue(json_decode($preview, true)['dry_run']);
    }
}
