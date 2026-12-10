<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Privacy;

/**
 * Kind of captured data passed to the DataRedactorInterface.
 */
enum CaptureType: string
{
    case Payload = 'payload';
    case Label = 'label';
    case Tags = 'tags';
    case Exception = 'exception';
    case HandlerResult = 'handler_result';
    case Stamp = 'stamp';
    case AuditDetails = 'audit_details';
}
