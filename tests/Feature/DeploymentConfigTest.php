<?php

test('render.yaml does not commit plaintext APP_KEY or REVERB_APP_SECRET values', function () {
    $renderYaml = file_get_contents(base_path('render.yaml'));

    expect($renderYaml)->not->toContain('base64:lIaIQLTRzpkDFv/Rv7a2UY7yKMjReXWj2KaOSd4aeao=');
    expect($renderYaml)->not->toContain('uhusoopdvye1o9opnju8');
    expect($renderYaml)->toContain('sync: false');
});

test('docker entrypoint forwards REDIS, BROADCAST, TURN, and DATABASE env vars', function () {
    $entrypoint = file_get_contents(base_path('docker/entrypoint.sh'));

    expect($entrypoint)->toContain('REDIS_');
    expect($entrypoint)->toContain('BROADCAST_');
    expect($entrypoint)->toContain('TURN_');
    expect($entrypoint)->toContain('DATABASE_');
});
