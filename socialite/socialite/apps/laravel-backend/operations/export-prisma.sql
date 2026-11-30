-- Run via psql -X -qAt -v ON_ERROR_STOP=1. The output is a private JSON Lines snapshot.
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL TIME ZONE 'UTC';

SELECT '{"format":"postiz-prisma-v1"}';

SELECT json_build_object('table', 'organizations', 'row', row_to_json(data))
FROM (
    SELECT source."id", source."name", source."description", source."streakSince", source."createdAt", source."updatedAt", source."deletedAt", source."allowTrial", source."isTrailing", source."shortlink"
    FROM "Organization" source
    ORDER BY source.id
) data;

SELECT json_build_object('table', 'users', 'row', row_to_json(data))
FROM (
    SELECT source."id", source."email", source."password", source."providerName", source."name", source."lastName", source."bio", source."audience", source."providerId", source."timezone", source."timezoneName", source."createdAt", source."updatedAt", source."lastReadNotifications", source."activated", source."account", source."connectedAccount", source."lastOnline", source."deletedAt", source."sendSuccessEmails", source."sendFailureEmails", source."sendStreakEmails"
    FROM "User" source
    ORDER BY source.id
) data;

SELECT json_build_object('table', 'organization_user', 'row', row_to_json(data))
FROM (
    SELECT source."id", source."userId", source."organizationId", source."disabled", source."role", source."createdAt", source."updatedAt"
    FROM "UserOrganization" source
    ORDER BY source.id
) data;

SELECT json_build_object('table', 'social_connections', 'row', row_to_json(data))
FROM (
    SELECT source."id", source."internalId", source."organizationId", source."name", source."profile", source."providerIdentifier", source."deletedAt", source."createdAt", source."updatedAt"
    FROM "Integration" source
    ORDER BY source.id
) data;

SELECT json_build_object('table', 'media', 'row', row_to_json(data))
FROM (
    SELECT source."id", source."name", source."originalName", source."path", source."organizationId", source."createdAt", source."updatedAt", source."deletedAt", source."alt", source."status",
           ARRAY(SELECT u.id FROM "User" u WHERE u."pictureId" = source.id ORDER BY u.id) AS "pictureUserIds"
    FROM "Media" source
    ORDER BY source.id
) data;

SELECT json_build_object('table', 'posts', 'row', row_to_json(data))
FROM (
    SELECT source."id", source."state", source."publishDate", source."organizationId", source."integrationId", source."content", source."delay", source."group", source."parentPostId", source."releaseId", source."releaseURL", source."image", source."submittedForOrderId", source."submittedForOrganizationId", source."intervalInDays", source."createdAt", source."updatedAt", source."deletedAt",
           EXISTS (SELECT 1 FROM "Post" child WHERE child."parentPostId" = source.id AND child."deletedAt" IS NULL) AS "hasChildren",
           count(*) FILTER (WHERE source."deletedAt" IS NULL) OVER (PARTITION BY source."organizationId", source."group") AS "groupSize"
    FROM "Post" source
    ORDER BY source.id
) data;

SELECT json_build_object('counts', json_build_object(
    'organizations', (SELECT count(*) FROM "Organization"),
    'users', (SELECT count(*) FROM "User"),
    'organization_user', (SELECT count(*) FROM "UserOrganization"),
    'social_connections', (SELECT count(*) FROM "Integration"),
    'media', (SELECT count(*) FROM "Media"),
    'posts', (SELECT count(*) FROM "Post")
));

COMMIT;
