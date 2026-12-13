<?php

namespace App\Http\Controllers;

use App\Models\BookingSetting;
use App\Models\LuckyDraw;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

/** The TV screen of a lucky draw. Public by unguessable token; it only ever sees masked phones. */
class LuckyDrawScreenController extends Controller
{
    public function screen(LuckyDraw $draw): View
    {
        return view('lucky-draw.screen', [
            'draw' => $draw,
            'logo' => ($logo = BookingSetting::get('site_logo')) ? asset('storage/'.$logo) : null,
            'brand' => [
                'primary' => self::hex(BookingSetting::get('primary_color'), '#05602b'),
                'secondary' => self::hex(BookingSetting::get('secondary_color'), '#0da74c'),
            ],
            'config' => [
                'urls' => [
                    'state' => route('lucky-draw.state', $draw->public_token),
                    'names' => route('lucky-draw.names', $draw->public_token),
                ],
                'applause' => ($sound = BookingSetting::get('lucky_draw_applause')) ? asset('storage/'.$sound) : '/sounds/applause.mp3',
                'i18n' => trans('lucky_draw.screen'),
            ],
        ]);
    }

    /** Settings go into an inline <style>: only a plain hex colour gets through. */
    private static function hex(?string $value, string $default): string
    {
        return preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', (string) $value) ? $value : $default;
    }

    public function state(LuckyDraw $draw): JsonResponse
    {
        return response()->json($draw->screenPayload());
    }

    public function names(LuckyDraw $draw): JsonResponse
    {
        return response()->json($draw->reelNames());
    }
}
