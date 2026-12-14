<?php

namespace Tests\Feature\Admin;

use App\Models\KycDocument;
use App\Models\KycProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Admin KYC review shows the uploaded documents (image preview + open link). */
class KycDocumentViewTest extends TestCase
{
    use RefreshDatabase;

    private User $super;
    private KycProfile $profile;
    private KycDocument $doc;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super_admin', 'admin', 'recharge_admin', 'reseller', 'client'] as $r) {
            Role::create(['name' => $r]);
        }
        $this->super = User::factory()->create(['role' => 'super_admin']);
        $this->super->assignRole('super_admin');

        Storage::fake('local');
        Storage::disk('local')->put('kyc/1/front.png', 'PNGDATA');
        $this->profile = KycProfile::factory()->create();
        $this->doc = KycDocument::create([
            'kyc_profile_id' => $this->profile->id, 'document_type' => 'id_front',
            'file_path' => 'kyc/1/front.png', 'original_name' => 'front.png',
            'mime_type' => 'image/png', 'file_size' => 7, 'status' => 'uploaded',
        ]);
    }

    public function test_admin_sees_the_image_on_the_review_page(): void
    {
        $url = route('admin.kyc.document', [$this->profile, $this->doc]);
        $this->actingAs($this->super)->get(route('admin.kyc.show', $this->profile))
            ->assertOk()->assertSee('<img src="' . $url . '"', false);
    }

    public function test_admin_gets_the_file(): void
    {
        $res = $this->actingAs($this->super)->get(route('admin.kyc.document', [$this->profile, $this->doc]));
        $res->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame('PNGDATA', $res->streamedContent());
        $this->assertStringContainsString('private', $res->headers->get('Cache-Control'));
    }

    public function test_image_is_inline_and_hardened(): void
    {
        $res = $this->actingAs($this->super)->get(route('admin.kyc.document', [$this->profile, $this->doc]));
        $this->assertStringStartsWith('inline', $res->headers->get('Content-Disposition'));
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('sandbox', $res->headers->get('Content-Security-Policy'));
    }

    public function test_unexpected_type_is_downloaded_not_rendered(): void
    {
        Storage::disk('local')->put('kyc/1/x.html', '<script>alert(1)</script>');
        $this->doc->update(['file_path' => 'kyc/1/x.html', 'original_name' => 'x.html', 'mime_type' => 'text/html']);
        $res = $this->actingAs($this->super)->get(route('admin.kyc.document', [$this->profile, $this->doc]));
        $res->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertStringStartsWith('attachment', $res->headers->get('Content-Disposition'));
    }

    public function test_document_of_another_profile_is_404(): void
    {
        $other = KycProfile::factory()->create();
        $this->actingAs($this->super)->get(route('admin.kyc.document', [$other, $this->doc]))->assertNotFound();
    }

    public function test_missing_file_is_404(): void
    {
        Storage::disk('local')->delete('kyc/1/front.png');
        $this->actingAs($this->super)->get(route('admin.kyc.document', [$this->profile, $this->doc]))->assertNotFound();
    }

    public function test_client_cannot_fetch_documents(): void
    {
        $client = User::factory()->create(['role' => 'client']);
        $client->assignRole('client');
        $res = $this->actingAs($client)->get(route('admin.kyc.document', [$this->profile, $this->doc]));
        $this->assertContains($res->getStatusCode(), [302, 403]);
    }

    // --- portal side: /kyc/document/{document} --------------------------------------

    private function portalUser(string $role, array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['role' => $role, 'kyc_status' => 'pending']);
        $u->assignRole($role);

        return $u;
    }

    public function test_owner_sees_own_document_hardened(): void
    {
        $owner = $this->portalUser('client');
        $this->profile->update(['user_id' => $owner->id]);
        $res = $this->actingAs($owner)->get(route('kyc.document', $this->doc));
        $res->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('sandbox', $res->headers->get('Content-Security-Policy'));
    }

    public function test_reseller_sees_own_clients_document_only(): void
    {
        $reseller = $this->portalUser('reseller');
        $owner = $this->portalUser('client', ['parent_id' => $reseller->id]);
        $this->profile->update(['user_id' => $owner->id]);
        $this->actingAs($reseller)->get(route('kyc.document', $this->doc))->assertOk();

        $otherReseller = $this->portalUser('reseller');
        $this->actingAs($otherReseller)->get(route('kyc.document', $this->doc))->assertForbidden();
    }

    public function test_other_client_is_forbidden(): void
    {
        $owner = $this->portalUser('client');
        $this->profile->update(['user_id' => $owner->id]);
        $this->actingAs($this->portalUser('client'))->get(route('kyc.document', $this->doc))->assertForbidden();
    }
}
