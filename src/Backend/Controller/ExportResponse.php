<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\Controller;

use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vivace\MessengerInsightBundle\Export\ExportRun;

/**
 * The streamed download of a started export: no caching, an attachment, the response keeps running after the client
 * disconnected so that the export is recognized as aborted, its temporary files are removed and its audit entry is
 * completed.
 *
 * @internal
 */
final class ExportResponse
{
    public static function of(ExportRun $run): StreamedResponse
    {
        $response = new StreamedResponse(static function () use ($run): void {
            $previous = ignore_user_abort(true);
            try {
                $run->writeTo('php://output', static function (): bool {
                    flush();

                    return 1 === connection_aborted();
                });
            } finally {
                ignore_user_abort((bool) $previous);
            }
        });
        self::headers($response, $run->format->contentType(), $run->filename);

        return $response;
    }

    public static function headers(StreamedResponse $response, string $contentType, string $filename): void
    {
        $response->headers->set('Content-Type', $contentType);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename));
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
    }
}
