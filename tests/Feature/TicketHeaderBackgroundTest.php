<?php

namespace Tests\Feature;

use App\Models\Booking;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class TicketHeaderBackgroundTest extends TestCase
{
    public function test_transparent_header_artwork_is_flattened_on_white(): void
    {
        $storage = sys_get_temp_dir().'/ticket-header-'.uniqid();
        File::makeDirectory($storage.'/app/public/avatars', 0755, true);

        $image = imagecreatetruecolor(2, 2);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagepng($image, $storage.'/app/public/avatars/MasarTicket.png');

        $original = $this->app->storagePath();
        Cache::forget('ticket_header_background_opaque_base64');

        try {
            $this->app->useStoragePath($storage);
            $uri = (new Booking)->getHeaderBackgroundBase64();
        } finally {
            $this->app->useStoragePath($original);
            Cache::forget('ticket_header_background_opaque_base64');
            File::deleteDirectory($storage);
        }

        $png = base64_decode(substr($uri, strlen('data:image/png;base64,')));

        $this->assertSame(2, ord($png[25]), 'PNG colour type must be RGB, without alpha');
        $this->assertSame(0xFFFFFF, imagecolorat(imagecreatefromstring($png), 0, 0));
    }
}
