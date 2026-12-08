<?php

use App\Models\User;

test('guests visiting the home page see the public schedule', function () {
    $response = $this->get(route('home'));
    $response->assertOk()->assertSeeText('Ближайшие игры');
});

test('authenticated users visiting the home page are redirected to analytics', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('home'));
    $response->assertRedirect(route('admin.analytics'));
});
