<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\BaseController;
use App\Models\Business\Business;
use App\Services\Business\BusinessProfileAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class BusinessSocialLinksController extends BaseController
{
    private const ALLOWED_HOSTS = [
        'facebook' => ['facebook.com', 'fb.com'],
        'instagram' => ['instagram.com'],
        'tiktok' => ['tiktok.com'],
        'youtube' => ['youtube.com', 'youtu.be'],
        'x' => ['x.com', 'twitter.com'],
    ];

    public function update(Request $request, Business $business, BusinessProfileAccess $access)
    {
        abort_unless(auth()->user()?->is_active, Response::HTTP_FORBIDDEN, 'Your account is disabled.');
        abort_unless($access->permissions($business)['can_manage_operations'], Response::HTTP_FORBIDDEN, 'You do not have permission to update this business profile.');

        $validated = $request->validate([
            'social_links' => ['present', 'array', 'max:5'],
            'social_links.*.platform' => ['required', 'string', 'in:facebook,instagram,tiktok,youtube,x', 'distinct'],
            'social_links.*.url' => ['required', 'string', 'url:http,https', 'max:2048'],
        ]);

        foreach ($validated['social_links'] as $index => $link) {
            $host = strtolower(rtrim((string) parse_url($link['url'], PHP_URL_HOST), '.'));
            $allowedHosts = self::ALLOWED_HOSTS[$link['platform']];
            $hostMatches = collect($allowedHosts)->contains(fn (string $allowed) => $host === $allowed || str_ends_with($host, '.'.$allowed));
            if (! $hostMatches) {
                throw ValidationException::withMessages([
                    "social_links.$index.url" => 'Enter a valid '.$link['platform'].' profile URL.',
                ]);
            }
        }

        $socialLinks = collect($validated['social_links'])
            ->map(fn (array $link) => ['platform' => $link['platform'], 'url' => trim($link['url'])])
            ->values()
            ->all();

        DB::transaction(function () use ($business, $socialLinks): void {
            $locked = Business::query()->lockForUpdate()->findOrFail($business->id);
            $locked->social_links = $socialLinks;
            $locked->save();
        });

        return $this->sendResponse(
            ['social_links' => $business->fresh()->social_links ?? []],
            'Business social links updated successfully.',
        );
    }
}
