<?php
declare(strict_types=1);

namespace Projects\Test\TestCase\Lib;

use App\Model\Entity\Log;
use Cake\I18n\DateTime;
use Cake\TestSuite\TestCase;
use Projects\Lib\ProjectLogGroups;

class ProjectLogGroupsTest extends TestCase
{
    /**
     * @param string $created Time.
     * @param string $html Text.
     * @param string|null $userId Author.
     * @return \App\Model\Entity\Log
     */
    private function log(string $created, string $html, ?string $userId = USER_ADMIN): Log
    {
        return new Log(['created' => new DateTime($created), 'descript' => $html, 'user_id' => $userId]);
    }

    /**
     * @return void
     */
    public function testAutomaticEntriesAreJoinedPerDayAndNotesStayApart(): void
    {
        $case = '<a href="/projects/projects-authorities/view/1">Elektro</a>: Mnenje prejeto.';
        $groups = ProjectLogGroups::group([
            $this->log('2026-12-16 10:00', $case),
            $this->log('2026-12-16 09:00', '<p>Klic z občino</p>'),
            $this->log('2026-12-16 08:00', $case),
            $this->log('2026-12-15 08:00', $case),
            $this->log('2026-12-15 07:00', '<p>Druga opomba</p>'),
        ]);

        $this->assertSame([true, false, true, false], array_column($groups, 'automatic'));
        $this->assertSame([2, 1, 1, 1], array_map(fn(array $group): int => count($group['logs']), $groups));
    }

    /**
     * @return void
     */
    public function testAutomaticEntriesAreKnownByAuthorOrText(): void
    {
        $document = __d(
            'projects',
            'A new {0} has been assigned to this project. Document: {1}. Issue date: {2}.',
            '<b>račun</b>',
            'P.1 (nujno?)',
            '1. 2. 2026',
        );
        $deleted = h(__d('projects', 'Authority case deleted: {0}', 'Občina "Grosuplje"'));

        $this->assertTrue(ProjectLogGroups::isAutomatic($this->log('2026-12-16', $document)));
        $this->assertTrue(ProjectLogGroups::isAutomatic($this->log('2026-12-16', $deleted)));
        $this->assertTrue(ProjectLogGroups::isAutomatic($this->log('2026-12-16', 'Karkoli', null)));
        $this->assertFalse(ProjectLogGroups::isAutomatic($this->log('2026-12-16', '<p>Občina: poklicati</p>')));
        $this->assertFalse(ProjectLogGroups::isAutomatic($this->log('2026-12-16', '')));
    }
}
