<?php

use App\Models\Absensi;
use App\Models\FaceEnrollment;
use App\Models\User;
use App\Services\FaceRecognitionService;
use Illuminate\Http\UploadedFile;

beforeEach(function () {
    config([
        'face_verification.enforcement_enabled' => true,
        'face_verification.minimum_similarity' => 0.363,
        'attendance.geofence.radius_meters' => 100,
        'attendance.geofence.locations.office' => [
            'latitude' => -6.3357454,
            'longitude' => 106.9457406,
        ],
        'attendance.geofence.locations.produksi' => [
            'latitude' => -6.3357454,
            'longitude' => 106.9457406,
        ],
        'attendance.geofence.bypass_emails' => [],
    ]);
});

function createApprovedFaceEnrollment(User $employee, array $embedding): FaceEnrollment
{
    return FaceEnrollment::query()->create([
        'user_id' => $employee->id,
        'status' => 'approved',
        'consent_version' => '2026-12-15-v1',
        'consented_at' => now(),
        'model_version' => FaceRecognitionService::MODEL_VERSION,
        'template' => $embedding,
    ]);
}

it('rejects attendance when the submitted face does not match the approved account', function () {
    $employee = User::factory()->create([
        'employment_type' => 'freelance',
        'work_location' => 'office',
    ]);
    $registered = array_fill(0, 128, 1.0);
    createApprovedFaceEnrollment($employee, $registered);
    $recognition = Mockery::mock(FaceRecognitionService::class);
    $recognition
        ->shouldReceive('extractEmbedding')
        ->once()
        ->andReturn(['status' => 'ok', 'embedding' => array_fill(0, 128, -1.0)]);
    $recognition->shouldReceive('cosineSimilarity')
        ->once()
        ->andReturn(0.0);
    $this->app->instance(FaceRecognitionService::class, $recognition);

    $this->actingAs($employee, 'sanctum')
        ->postJson('/api/v1/absensi/masuk', [
            'foto' => UploadedFile::fake()->image('other-person.jpg'),
            'lat' => -6.3357454,
            'lng' => 106.9457406,
            'status' => 'hadir',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'face_verification_required');

    expect(Absensi::query()->where('user_id', $employee->id)->exists())->toBeFalse();
});

it('requires HR-approved enrollment before regular attendance when enforcement is enabled', function () {
    $employee = User::factory()->create([
        'employment_type' => 'freelance',
        'work_location' => 'office',
    ]);

    $this->mock(FaceRecognitionService::class)
        ->shouldNotReceive('extractEmbedding');

    $this->actingAs($employee, 'sanctum')
        ->postJson('/api/v1/absensi/masuk', [
            'foto' => UploadedFile::fake()->image('selfie.jpg'),
            'lat' => -6.3357454,
            'lng' => 106.9457406,
            'status' => 'hadir',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'face_verification_required');

    expect(Absensi::query()->where('user_id', $employee->id)->exists())->toBeFalse();
});

it('returns actionable verification errors without turning them into server failures', function () {
    $employee = User::factory()->create([
        'employment_type' => 'freelance',
        'work_location' => 'office',
    ]);
    createApprovedFaceEnrollment($employee, array_fill(0, 128, 1.0));
    $recognition = Mockery::mock(FaceRecognitionService::class);
    $recognition->shouldReceive('extractEmbedding')
        ->once()
        ->andReturn(['status' => 'no_face']);
    $this->app->instance(FaceRecognitionService::class, $recognition);

    $this->actingAs($employee, 'sanctum')
        ->postJson('/api/v1/absensi/masuk', [
            'foto' => UploadedFile::fake()->image('no-face.jpg'),
            'lat' => -6.3357454,
            'lng' => 106.9457406,
            'status' => 'hadir',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'no_face')
        ->assertJsonValidationErrors('foto');
});

it('returns service-unavailable when face verification cannot be run', function () {
    $employee = User::factory()->create([
        'employment_type' => 'freelance',
        'work_location' => 'office',
    ]);
    createApprovedFaceEnrollment($employee, array_fill(0, 128, 1.0));
    $recognition = Mockery::mock(FaceRecognitionService::class);
    $recognition->shouldReceive('extractEmbedding')
        ->once()
        ->andThrow(new RuntimeException('worker unavailable'));
    $this->app->instance(FaceRecognitionService::class, $recognition);

    $this->actingAs($employee, 'sanctum')
        ->postJson('/api/v1/absensi/masuk', [
            'foto' => UploadedFile::fake()->image('selfie.jpg'),
            'lat' => -6.3357454,
            'lng' => 106.9457406,
            'status' => 'hadir',
        ])
        ->assertServiceUnavailable()
        ->assertJsonPath('code', 'face_verification_unavailable');
});

it('requires a matching face for check-out as well as check-in', function () {
    $this->travelTo(now()->setTime(18, 0));
    $employee = User::factory()->create([
        'employment_type' => 'freelance',
        'work_location' => 'office',
    ]);
    createApprovedFaceEnrollment($employee, array_fill(0, 128, 1.0));
    $attendance = Absensi::query()->create([
        'user_id' => $employee->id,
        'status' => 'hadir',
        'check_in_at' => now()->setTime(8, 0),
        'status_approval' => 'approved',
    ]);
    $recognition = Mockery::mock(FaceRecognitionService::class);
    $recognition
        ->shouldReceive('extractEmbedding')
        ->once()
        ->andReturn(['status' => 'ok', 'embedding' => array_fill(0, 128, -1.0)]);
    $recognition->shouldReceive('cosineSimilarity')
        ->once()
        ->andReturn(0.0);
    $this->app->instance(FaceRecognitionService::class, $recognition);

    $this->actingAs($employee, 'sanctum')
        ->postJson('/api/v1/absensi/pulang', [
            'foto' => UploadedFile::fake()->image('other-person.jpg'),
            'lat' => -6.3357454,
            'lng' => 106.9457406,
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'face_verification_required');

    expect($attendance->fresh()->check_out_at)->toBeNull();
});

it('allows attendance when the submitted face matches the approved account', function () {
    $employee = User::factory()->create([
        'employment_type' => 'freelance',
        'work_location' => 'office',
    ]);
    createApprovedFaceEnrollment($employee, array_fill(0, 128, 1.0));
    $recognition = Mockery::mock(FaceRecognitionService::class);
    $recognition
        ->shouldReceive('extractEmbedding')
        ->once()
        ->andReturn(['status' => 'ok', 'embedding' => array_fill(0, 128, 1.0)]);
    $recognition->shouldReceive('cosineSimilarity')
        ->once()
        ->andReturn(1.0);
    $this->app->instance(FaceRecognitionService::class, $recognition);

    $this->actingAs($employee, 'sanctum')
        ->postJson('/api/v1/absensi/masuk', [
            'foto' => UploadedFile::fake()->image('selfie.jpg'),
            'lat' => -6.3357454,
            'lng' => 106.9457406,
            'status' => 'hadir',
        ])
        ->assertCreated();

    expect(Absensi::query()->where('user_id', $employee->id)->where('status', 'hadir')->exists())
        ->toBeTrue();
});

it('checks the account face for overtime attendance', function () {
    $this->travelTo(now()->setTime(18, 0));
    $employee = User::factory()->create([
        'employment_type' => 'freelance',
        'work_location' => 'office',
    ]);
    createApprovedFaceEnrollment($employee, array_fill(0, 128, 1.0));
    $attendance = Absensi::query()->create([
        'user_id' => $employee->id,
        'status' => 'hadir',
        'check_in_at' => now()->setTime(8, 0),
        'status_approval' => 'approved',
    ]);
    $recognition = Mockery::mock(FaceRecognitionService::class);
    $recognition->shouldReceive('extractEmbedding')
        ->once()
        ->andReturn(['status' => 'ok', 'embedding' => array_fill(0, 128, -1.0)]);
    $recognition->shouldReceive('cosineSimilarity')
        ->once()
        ->andReturn(0.0);
    $this->app->instance(FaceRecognitionService::class, $recognition);

    $this->actingAs($employee, 'sanctum')
        ->postJson('/api/v1/absensi/lembur', [
            'foto' => UploadedFile::fake()->image('other-person.jpg'),
            'jam_mulai' => '18:00',
            'jam_selesai' => '19:00',
            'istirahat' => false,
            'keterangan' => 'Pekerjaan tambahan',
            'lat' => -6.3357454,
            'lng' => 106.9457406,
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'face_verification_required');

    expect(Absensi::query()->where('parent_id', $attendance->id)->exists())->toBeFalse();
});
