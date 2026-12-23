<?php

namespace Tests\Feature\Auth;

use App\Models\Transect;
use App\Models\User;
use Tests\TestCase;

class BookmarkTest extends TestCase
{
    private function user(string $email = 'a@webgis.test'): User
    {
        return User::create(['name' => 'U', 'email' => $email, 'password' => 'password', 'role' => 'viewer']);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/yeu-thich')->assertRedirect('/dang-nhap');
        $this->post('/yeu-thich', ['transect_code' => 'T01'])->assertRedirect('/dang-nhap');
    }

    public function test_user_saves_updates_and_lists_own_bookmark(): void
    {
        $code = Transect::query()->value('transect_code');
        $this->assertNotNull($code);
        $u = $this->user();

        $this->actingAs($u)->post('/yeu-thich', ['transect_code' => $code, 'note' => 'xói mạnh'])->assertRedirect('/yeu-thich');
        $this->actingAs($u)->post('/yeu-thich', ['transect_code' => $code, 'note' => 'đã kiểm tra'])->assertRedirect('/yeu-thich');

        $this->assertSame(1, $u->bookmarks()->count());
        $this->actingAs($u)->get('/yeu-thich')->assertOk()->assertSee('đã kiểm tra')->assertDontSee('xói mạnh');
    }

    public function test_unknown_transect_is_rejected(): void
    {
        $this->actingAs($this->user())->post('/yeu-thich', ['transect_code' => 'KHONG-CO'])->assertSessionHasErrors('transect_code');
    }

    public function test_users_cannot_see_or_delete_each_others_bookmarks(): void
    {
        $code = Transect::query()->value('transect_code');
        $a = $this->user('a@webgis.test');
        $b = $this->user('b@webgis.test');
        $mine = $a->bookmarks()->create(['transect_code' => $code, 'note' => 'riêng tư của A']);

        $this->actingAs($b)->get('/yeu-thich')->assertDontSee('riêng tư của A');
        $this->actingAs($b)->delete("/yeu-thich/{$mine->id}")->assertNotFound();
        $this->assertDatabaseHas('user_bookmarks', ['id' => $mine->id]);

        $this->actingAs($a)->delete("/yeu-thich/{$mine->id}")->assertRedirect('/yeu-thich');
        $this->assertDatabaseMissing('user_bookmarks', ['id' => $mine->id]);
    }

    public function test_star_button_flow_saves_lists_and_removes_by_code_as_json(): void
    {
        $code = Transect::query()->value('transect_code');
        $u = $this->user();

        $this->actingAs($u)->postJson('/yeu-thich', ['transect_code' => $code])->assertOk()->assertJson(['saved' => true]);
        $this->actingAs($u)->getJson('/yeu-thich/ma')->assertOk()->assertJsonPath('codes.0', $code)->assertJsonStructure(['token']);
        $this->actingAs($u)->deleteJson("/yeu-thich/ma/{$code}")->assertOk()->assertJson(['saved' => false]);
        $this->actingAs($u)->getJson('/yeu-thich/ma')->assertJsonPath('codes', []);
    }

    public function test_guest_gets_null_codes_and_cannot_write(): void
    {
        $this->getJson('/yeu-thich/ma')->assertOk()->assertExactJson(['codes' => null, 'token' => null]);
        $this->postJson('/yeu-thich', ['transect_code' => 'T01'])->assertUnauthorized();
        $this->deleteJson('/yeu-thich/ma/T01')->assertUnauthorized();
    }
}
