<?php

use App\Models\User;

test('session cookie uses an app-specific name', function () {
    expect(config('session.cookie'))->toBe('sistemabsensi_session');
});

test('login screen can be rendered', function () {
    $response = $this->get('/login');

    $response->assertStatus(200)
        ->assertSee('Selamat datang kembali!')
        ->assertSee('Kerja Nyaman, Tim Produktif')
        ->assertSee('Ilustrasi karyawan sedang bekerja')
        ->assertSee('x-bind:type="visible ? \'text\' : \'password\'"', false)
        ->assertSee('x-bind:aria-label="visible ? \'Sembunyikan kata sandi\' : \'Lihat kata sandi\'"', false)
        ->assertSee('login-arm-left', false);
});

test('HRD can authenticate using the login screen', function () {
    $user = User::factory()->create(['role' => 'hrd']);

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('admin.absensi.index', absolute: false));
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post('/logout');

    $this->assertGuest();
    $response->assertRedirect('/');
});
