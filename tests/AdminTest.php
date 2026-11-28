<?php

namespace BradTipper\EmailLog\Tests;

use BradTipper\EmailLog\Admin\EmailLogAdmin;
use BradTipper\EmailLog\EmailLogger;
use BradTipper\EmailLog\Model\EmailLogEntry;
use SilverStripe\Core\Config\Config;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\GridField\GridFieldExportButton;
use SilverStripe\Forms\GridField\GridFieldFilterHeader;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;

class AdminTest extends EmailLogTestCase
{
    /**
     * @return string[] sorted subjects in one of the grids on a member's Emails tab
     */
    private function subjects(Member $member, string $grid): array
    {
        $list = $member->getCMSFields()->dataFieldByName($grid)->getList();
        $subjects = [];
        foreach ($list as $entry) {
            $subjects[] = $entry->Subject;
        }
        sort($subjects);
        return $subjects;
    }

    public function testMemberShowsEmailsToThemAndFromTheirActions(): void
    {
        $alice = $this->member('alice@example.com');
        $bob = $this->member('bob@example.com');

        $this->logInAs($alice);
        $this->email('BOB@example.com', 'alice to bob')->send();
        $this->logInAs($bob);
        // Listed twice, shown once
        $this->email('alice@example.com', 'bob to alice')->setCC('alice@example.com')->send();
        $this->logOut();
        $this->email('stranger@example.com', 'to nobody')->send();

        $this->logInWithPermission('ADMIN');
        $this->assertSame(['alice to bob'], $this->subjects($alice, 'EmailLogTriggered'));
        $this->assertSame(['bob to alice'], $this->subjects($alice, 'EmailLogReceived'));
        $this->assertSame(['alice to bob'], $this->subjects($bob, 'EmailLogReceived'));
        $grid = $alice->getCMSFields()->dataFieldByName('EmailLogReceived');
        $this->assertSame(1, $grid->getList()->count());

        // The link is to the member, so it survives a change of address
        $alice->Email = 'alice.new@example.com';
        $alice->write();
        $this->assertSame(['bob to alice'], $this->subjects($alice, 'EmailLogReceived'));
    }

    public function testMemberGridsRenderAndFollowConfig(): void
    {
        $this->logInWithPermission('ADMIN');
        $admin = Security::getCurrentUser();
        $this->email($admin->Email, 'for the admin')->send();

        $response = $this->get('admin/security/users/EditForm/field/users/item/' . $admin->ID . '/edit');
        $this->assertSame(200, $response->getStatusCode());
        foreach (['Emails sent to this user', 'Emails triggered by this user', 'for the admin'] as $text) {
            $this->assertStringContainsString($text, $response->getBody());
        }
        $grid = $admin->getCMSFields()->dataFieldByName('EmailLogReceived');
        $this->assertNotNull($grid->getConfig()->getComponentByType(GridFieldFilterHeader::class));
        $this->assertNotNull($grid->getConfig()->getComponentByType(GridFieldExportButton::class));

        Config::modify()->set(EmailLogAdmin::class, 'member_view', false);
        $this->assertNull($admin->getCMSFields()->dataFieldByName('EmailLogReceived'));

        Config::modify()->set(EmailLogAdmin::class, 'member_view', true);
        $this->logOut();
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $this->assertNull($admin->getCMSFields()->dataFieldByName('EmailLogReceived'));
        $this->assertNull($admin->getCMSFields()->dataFieldByName('EmailLogTriggered'));
    }

    public function testViews(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->email(subject: 'Went out fine')->send();
        EmailLogger::singleton()->record($this->email(subject: 'Bounced badly'), 'failed');

        $all = $this->get('admin/email-log')->getBody();
        $this->assertStringContainsString('Went out fine', $all);
        $this->assertStringContainsString('Bounced badly', $all);
        $this->assertStringContainsString('GridField_all_SearchForm', $all);

        $failed = $this->get('admin/email-log/failed')->getBody();
        $this->assertStringContainsString('Bounced badly', $failed);
        $this->assertStringNotContainsString('Went out fine', $failed);

        $views = EmailLogAdmin::config()->get('views');
        $views['failed'] = false;
        Config::modify()->set(EmailLogAdmin::class, 'views', $views);
        $this->assertStringNotContainsString('admin/email-log/failed', $this->get('admin/email-log')->getBody());
    }

    public function testSearchFilters(): void
    {
        $this->email('findme@example.com', 'Invoice 42')->send();
        $this->email('other@example.com', 'Newsletter')->send();
        $context = EmailLogEntry::singleton()->getDefaultSearchContext();
        $today = date('Y-m-d');

        $this->assertSame(1, $context->getQuery(['To' => 'findme'])->count());
        $this->assertSame(1, $context->getQuery(['Subject' => 'Invoice'])->count());
        $this->assertSame(1, $context->getQuery(['q' => 'Newsletter'])->count());
        $this->assertSame(2, $context->getQuery(['Status' => 'sent'])->count());
        $dates = ['Created_SearchFrom' => $today, 'Created_SearchTo' => $today];
        $this->assertSame(2, $context->getQuery($dates)->count());
    }

    public function testDetailViewSandboxesEmailHtml(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->email(subject: '<script>alert(1)</script>')
            ->html('<p>"quoted"</p><script>alert(2)</script><img src="https://tracker.test/pixel.gif">')
            ->send();
        $id = $this->last()->ID;

        $response = $this->get("admin/email-log/all/EditForm/field/all/item/{$id}/view");
        $body = $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('sandbox=""', $body);
        $this->assertStringContainsString('Content-Security-Policy', $body);
        // The message only appears escaped, inside the frame's srcdoc
        $this->assertStringNotContainsString('<script>alert', $body);
        $this->assertStringNotContainsString('<img src="https://tracker.test', $body);
        $this->assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $body);
    }

    public function testExportLeavesBodiesOut(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->email(subject: 'Exported')->text('BODY-TEXT')->send();
        $member = Security::getCurrentUser();
        $this->logInAs($member);

        $grid = $member->getCMSFields()->dataFieldByName('EmailLogTriggered');
        $this->email(subject: 'By the admin')->text('BODY-TEXT')->send();
        $csv = $grid->getConfig()->getComponentByType(GridFieldExportButton::class)->generateExportFileData(
            $member->getCMSFields()->dataFieldByName('EmailLogTriggered')
                ->setForm(Form::create(null, 'Form', null, null))
        );

        $this->assertStringContainsString('By the admin', $csv);
        $this->assertStringNotContainsString('BODY-TEXT', $csv);
        $this->assertStringNotContainsString(EmailLogEntry::class, $csv);
    }

    public function testEntriesAreReadOnly(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->email()->send();
        $entry = $this->last();

        $this->assertTrue($entry->canView());
        $this->assertFalse($entry->canEdit());
        $this->assertFalse($entry->canDelete());
        $this->assertFalse($entry->canCreate());
    }
}
