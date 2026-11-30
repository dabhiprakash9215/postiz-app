-- Synthetic data for a disposable PostgreSQL database initialized with the Prisma schema.
BEGIN;

INSERT INTO "Organization" (id, name, "updatedAt")
VALUES ('00000000-0000-4000-8000-000000000001', 'Staging rehearsal', '2026-11-29 12:34:56.789'),
       ('00000000-0000-4000-8000-000000000002', 'Second workspace', '2026-11-29 12:34:56.789');

INSERT INTO "Media" (id, name, "originalName", path, "organizationId", "updatedAt", alt)
VALUES ('00000000-0000-4000-8000-000000000010', 'rehearsal.png', 'rehearsal.png', '/uploads/rehearsal.png',
        '00000000-0000-4000-8000-000000000001', '2026-11-29 12:34:56.789', 'Fixture image');

INSERT INTO "User" (id, email, password, "providerName", name, timezone, "pictureId", "updatedAt")
VALUES ('00000000-0000-4000-8000-000000000020', 'owner@example.test',
        '$2b$10$OEwHnvBxVA8bNOXVn4Zug.tKleNbkDUSUy2WBEx54giv3eNngOiv2', 'LOCAL', 'Fixture owner', 0,
        '00000000-0000-4000-8000-000000000010', '2026-11-29 12:34:56.789'),
       ('00000000-0000-4000-8000-000000000021', 'oauth@example.test', NULL, 'GOOGLE', 'Fixture OAuth', 0,
        NULL, '2026-11-29 12:34:56.789');

INSERT INTO "UserOrganization" (id, "userId", "organizationId", role, disabled, "updatedAt")
VALUES ('00000000-0000-4000-8000-000000000030', '00000000-0000-4000-8000-000000000020',
        '00000000-0000-4000-8000-000000000001', 'SUPERADMIN', false, '2026-11-29 12:34:56.789'),
       ('00000000-0000-4000-8000-000000000031', '00000000-0000-4000-8000-000000000021',
        '00000000-0000-4000-8000-000000000002', 'USER', true, '2026-11-29 12:34:56.789');

INSERT INTO "Integration" (id, "internalId", "organizationId", name, profile, "providerIdentifier", type, token, "updatedAt")
VALUES ('rehearsal-bluesky', 'did:plc:rehearsal', '00000000-0000-4000-8000-000000000001',
        'Fixture Bluesky', 'fixture.bsky.social', 'bluesky', 'social', 'fixture-token-excluded', '2026-11-29 12:34:56.789'),
       ('rehearsal-mastodon', '12345', '00000000-0000-4000-8000-000000000001',
        'Fixture Mastodon', 'fixture', 'mastodon', 'social', 'fixture-token-excluded', '2026-11-29 12:34:56.789'),
       ('rehearsal-other', '1234', '00000000-0000-4000-8000-000000000001',
        'Fixture other', NULL, 'linkedin', 'social', 'fixture-token-excluded', '2026-11-29 12:34:56.789');

INSERT INTO "Post" (id, state, "publishDate", "organizationId", "integrationId", content, "group", "parentPostId",
                    "releaseId", "releaseURL", image, "updatedAt")
VALUES ('rehearsal-draft', 'DRAFT', '2026-11-29 12:34:56.789', '00000000-0000-4000-8000-000000000001',
        'rehearsal-bluesky', '<p>Hello &amp; नमस्ते<br>Second line</p>', 'fixture-draft', NULL,
        NULL, NULL, '[{"id":"00000000-0000-4000-8000-000000000010","alt":"Post alt"}]', '2026-11-29 12:34:56.789'),
       ('rehearsal-held', 'QUEUE', '2099-11-29 12:34:56.789', '00000000-0000-4000-8000-000000000001',
        'rehearsal-bluesky', 'Held until reviewed', 'fixture-held', NULL, NULL, NULL, NULL, '2026-11-29 12:34:56.789'),
       ('rehearsal-receipt', 'QUEUE', '2026-11-29 12:34:56.789', '00000000-0000-4000-8000-000000000001',
        'rehearsal-bluesky', 'Receipt for an ambiguous workflow', 'fixture-receipt', NULL,
        'at://did:plc:rehearsal/app.bsky.feed.post/example', 'https://bsky.app/profile/fixture.bsky.social/post/example',
        NULL, '2026-11-29 12:34:56.789'),
       ('rehearsal-thread', 'QUEUE', '2099-11-29 12:34:56.789', '00000000-0000-4000-8000-000000000001',
        'rehearsal-bluesky', 'Thread parent', 'fixture-thread', NULL, NULL, NULL, NULL, '2026-11-29 12:34:56.789'),
       ('rehearsal-child', 'DRAFT', '2099-11-29 12:34:56.789', '00000000-0000-4000-8000-000000000001',
        'rehearsal-bluesky', 'Thread reply', 'fixture-thread', 'rehearsal-thread', NULL, NULL, NULL, '2026-11-29 12:34:56.789'),
       ('rehearsal-unavailable', 'QUEUE', '2099-11-29 12:34:56.789', '00000000-0000-4000-8000-000000000001',
        'rehearsal-other', 'Unsupported channel', 'fixture-unavailable', NULL, NULL, NULL, NULL, '2026-11-29 12:34:56.789');

COMMIT;
