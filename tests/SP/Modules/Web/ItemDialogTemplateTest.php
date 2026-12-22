<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Modules\Web;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserGroup;
use SP\Domain\User\Models\UserProfile;
use SP\Modules\Web\Mvc\View\Components\SelectItem;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Tests\IntegrationTestCase;

#[Group('integration')]
final class ItemDialogTemplateTest extends IntegrationTestCase
{
    #[Test]
    public function profileUsageEscapesStoredLogins(): void
    {
        $view = $this->view();
        $view->addTemplate('user_profile', 'itemshow');
        $view->assign('isView', true);
        $view->assign('profile', new UserProfile(['name' => 'Operators']));
        $view->assign('profileData', new ProfileData());
        $view->assign('usedBy', [(object)['login' => '<i>login</i> & test']]);

        self::assertStringContainsString('&lt;i&gt;login&lt;/i&gt; &amp; test', $view->render());
    }

    #[Test]
    public function detailsOnlyEditExcludesSecurityFieldsAndCustomValues(): void
    {
        $view = $this->view();
        $view->addTemplate('user', 'itemshow');
        $view->assign('user', new User(['name' => 'A & B', 'login' => 'hidden-login', 'notes' => '</textarea><b>']));
        $view->assign('detailsOnly', true);
        $view->assign('customFields', ['must-not-render']);
        $view->assign('ctx_userIsAdminApp', true);
        $html = $view->render();

        self::assertStringContainsString('value="A &amp; B"', $html);
        self::assertStringContainsString('&lt;/textarea&gt;&lt;b&gt;', $html);
        foreach (['hidden-login', 'must-not-render', 'options-panel', 'userprofile_id', 'usergroup_id', 'isLdap'] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $html);
        }
    }

    #[Test]
    public function directoryResultsProvideAnEmptyTargetAndEscapeTheHeading(): void
    {
        $view = $this->view();
        $view->addTemplate('results', 'itemshow');
        $view->assign('header', '<b>Results</b>');
        $view->assign('results', ['not-in-template']);
        $html = $view->render();

        self::assertStringContainsString('&lt;b&gt;Results&lt;/b&gt;', $html);
        self::assertStringContainsString('id="ldap-results"', $html);
        self::assertStringContainsString('<div class="list-wrap"></div>', $html);
        self::assertStringNotContainsString('not-in-template', $html);
    }

    #[Test]
    public function groupSeparatesMembersFromPrimaryReferencesAndEscapesBothLists(): void
    {
        $member = new SelectItem(1, 'A & B');
        $member->setSelected(true);
        $view = $this->view();
        $view->addTemplate('user_group', 'itemshow');
        $view->assign('isView', true);
        $view->assign('group', new UserGroup(['name' => 'Operators']));
        $view->assign('users', [$member, new SelectItem(2, 'not-a-member')]);
        $view->assign('usedBy', [
            (object)['ref' => 'UserGroup', 'name' => 'A & B', 'login' => 'explicit'],
            (object)['ref' => 'User', 'name' => '<i>Other</i>', 'login' => 'primary'],
        ]);
        $html = $view->render();

        self::assertStringNotContainsString('not-a-member', $html);
        self::assertSame(2, substr_count($html, 'A &amp; B'));
        self::assertStringContainsString('A &amp; B (explicit)*', $html);
        self::assertStringContainsString('&lt;i&gt;Other&lt;/i&gt; (primary)', $html);
        self::assertStringNotContainsString('(primary)*', $html);
        self::assertStringContainsString('(*) Listed in group', $html);
    }

    private function view(): TemplateInterface
    {
        return $this->buildContainer(self::buildRequest('get', 'index.php'))->get(TemplateInterface::class);
    }
}
