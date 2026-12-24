<?php

namespace Iquesters\Community\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Iquesters\Community\Models\MemberRecord;
use Iquesters\Community\Support\AdminMemberships;
use Iquesters\Community\Support\CommunityAccess;
use Iquesters\Community\Support\MemberDirectory;
use Iquesters\Community\Support\OrganisationResolver;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * GET /api/community/v1/me/directory/{organisation uid}?q=&page=   (Bearer token)
 *
 * The organisation's directory for its approved members (and super-admins): name, school
 * details and the public fields, never an email or mobile. Anyone else: 403.
 */
class DirectoryApiController extends Controller
{
    private const PER_PAGE = 25;

    public function __invoke(Request $request, string $uid): JsonResponse
    {
        $user = $request->user();
        // As the website: an organisation's admins are its members already.
        AdminMemberships::ensureFor($user);
        $organisation = OrganisationResolver::isMultiple()
            ? OrganisationResolver::choices()->firstWhere('uid', $uid)
            : OrganisationResolver::default();
        if (! $organisation || $organisation->uid !== $uid) {
            return ApiResponse::notFound('Organisation not found.');
        }
        if (! CommunityAccess::isPlatformAdmin($user) && ! CommunityAccess::approvedMembership($user, (int) $organisation->id)) {
            return ApiResponse::forbidden('The directory is for approved members.');
        }

        $page = max(1, (int) $request->query('page', 1));
        $offset = ($page - 1) * self::PER_PAGE;
        $result = MemberDirectory::page([(int) $organisation->id], $request, $offset, self::PER_PAGE);
        $fields = MemberDirectory::publicFields();

        $rows = $result['rows']->map(function (MemberRecord $member) use ($fields) {
            $row = MemberDirectory::row($member, $fields);

            return [
                'uid' => $row['uid'],
                'name' => $row['name'],
                'school' => $row['school'] ?: null,
                'details' => collect($fields)
                    ->filter(fn ($field) => filled($row[$field['id']]))
                    ->map(fn ($field) => ['label' => $field['label'], 'value' => (string) $row[$field['id']]])
                    ->values()->all(),
            ];
        })->values()->all();

        return ApiResponse::success($rows, 'Directory.', 200, [
            'organisation' => ['uid' => $organisation->uid, 'name' => $organisation->name],
            'pagination' => ['total' => $result['total'], 'page' => $page, 'per_page' => self::PER_PAGE, 'has_more' => $offset + count($rows) < $result['total']],
        ]);
    }
}
