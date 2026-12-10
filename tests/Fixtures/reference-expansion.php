<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

use Symfony\Component\Uid\Uuid;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Tracking\DeliveryContext;
use Vivace\MessengerInsightBundle\Tracking\DispatchKind;
use Vivace\MessengerInsightBundle\Tracking\ExecutionContext;
use Vivace\MessengerInsightBundle\Tracking\ExecutionReport;
use Vivace\MessengerInsightBundle\Tracking\Time;
use Vivace\MessengerInsightBundle\Tracking\TrackingDecision;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$decision = new TrackingDecision(true, true, true, false);
$delivery = new DeliveryContext('d-q08', 'async', Time::nowMs(), Uuid::v7()->toRfc4122(), 1, $decision);
$context = new ExecutionContext(Uuid::v7(), Uuid::v7()->toRfc4122(), 1, DispatchKind::Worker, 'App\\Message', 'async', Time::now(), null, 1, hrtime(true), $decision);
$context->handlerStarted = true;
$context->finishedAt = Time::now();
$context->handlers = [['name' => 'App\\H::__invoke', 'status' => 'success', 'run_ms' => 1.5, 'memory_delta' => 10, 'error_class' => null]];
$delivery->execution = $context;
$delivery->claimed = true;
$delivery->handlerStarted = true;
$delivery->executorPid = 4242;
$report = ExecutionReport::fromDelivery($delivery, 262_144);
assert(null !== $report);
$data = $report->toArray();
assert(is_array($data['execution']));

$shared = str_repeat('x', 100_000);
$payload = [];
for ($i = 0; $i < 3_000; ++$i) {
    $payload[] = &$shared;
}
$data['execution']['payload'] = $payload;
$stored = strlen(serialize($data));
$taken = ExecutionReport::fromArray($data, 'd-q08', 262_144, new Limits());
echo json_encode(['rejected' => null === $taken, 'stored_bytes' => $stored, 'peak_mb' => round(memory_get_peak_usage() / 1048576, 1)]), "\n";
