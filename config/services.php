<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Vivace\MessengerInsightBundle\Capture\CaptureService;
use Vivace\MessengerInsightBundle\Diagnostics\IntegrationDiagnostics;
use Vivace\MessengerInsightBundle\Flow\FlowResolver;
use Vivace\MessengerInsightBundle\Integration\NativeMessageMetadata;
use Vivace\MessengerInsightBundle\Journal\CircuitBreaker;
use Vivace\MessengerInsightBundle\Journal\ExecutionRecorder;
use Vivace\MessengerInsightBundle\Metadata\MailerOptions;
use Vivace\MessengerInsightBundle\Metadata\MetadataResolver;
use Vivace\MessengerInsightBundle\Privacy\DataRedactorInterface;
use Vivace\MessengerInsightBundle\Privacy\Limits;
use Vivace\MessengerInsightBundle\Privacy\NullDataRedactor;
use Vivace\MessengerInsightBundle\Privacy\Redaction;
use Vivace\MessengerInsightBundle\Read\AuditLog;
use Vivace\MessengerInsightBundle\Read\ExecutionRepository;
use Vivace\MessengerInsightBundle\Read\KeysetCursor;
use Vivace\MessengerInsightBundle\Statistics\StatisticsProvider;
use Vivace\MessengerInsightBundle\Tracking\ContextStore;
use Vivace\MessengerInsightBundle\Tracking\DispatchMiddleware;
use Vivace\MessengerInsightBundle\Tracking\ExecutionFinisher;
use Vivace\MessengerInsightBundle\Tracking\ExecutionReportChannel;
use Vivace\MessengerInsightBundle\Tracking\SyncCompletion;
use Vivace\MessengerInsightBundle\Tracking\TrackingDiagnostics;
use Vivace\MessengerInsightBundle\Tracking\TrackingListener;
use Vivace\MessengerInsightBundle\Tracking\TrackingMiddleware;
use Vivace\MessengerInsightBundle\Tracking\TrackingPolicy;
use Vivace\MessengerInsightBundle\Tracking\TransactionLevels;
use Vivace\MessengerInsightBundle\Tracking\WorkerIdentity;
use Vivace\MessengerInsightBundle\Transport\TransportDiagnostics;
use Vivace\MessengerInsightBundle\Transport\TransportRedaction;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/*
 * Core services, loaded only with enabled: true (kill-switch). Service ids are internal. The public API (README, "Developer
 * API") is reached through dependency injection by class: the read services, the action services, the exports and the
 * pruner (class aliases), the extension interfaces (DataRedactorInterface, label and tag resolvers), the attributes and
 * stamps and the eight events. Container-public ids exist only where native executor processes need them.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $p = 'vivace_messenger_insight.';

    // services reference "logger" directly: MonologBundle's channel pass only replaces references to exactly "logger"
    // (channel "messenger_insight"); the alias stays as internal name
    $services->alias($p.'logger', 'logger');

    // public extension point: the application overrides the alias with its own implementation
    $services->set(NullDataRedactor::class);
    $services->alias(DataRedactorInterface::class, NullDataRedactor::class);

    $services->set($p.'limits', Limits::class)
        ->factory([Limits::class, 'fromConfig'])
        ->args([param($p.'limits')]);

    $services->set($p.'redaction', Redaction::class)
        ->args([service(DataRedactorInterface::class)]);

    $services->set($p.'capture', CaptureService::class)
        ->args([service($p.'redaction'), service($p.'limits'), param($p.'tracking.capture_stacktrace')]);

    $services->set($p.'metadata', MetadataResolver::class)
        ->args([
            service($p.'redaction'),
            service($p.'limits'),
            inline_service(NativeMessageMetadata::class)->args([
                inline_service(MailerOptions::class)->args([
                    '%'.$p.'mailer.enabled%',
                    '%'.$p.'mailer.subject_in_label%',
                    '%'.$p.'mailer.recipient_in_label%',
                    '%'.$p.'mailer.recipient_count_in_label%',
                ]),
            ]),
            tagged_iterator($p.'label_resolver'),
            tagged_iterator($p.'tag_resolver'),
            service('logger')->ignoreOnInvalid(),
        ])
        ->tag('monolog.logger', ['channel' => 'messenger_insight']);

    $services->set($p.'policy', TrackingPolicy::class)
        ->args([
            param($p.'tracking.async'),
            param($p.'tracking.sync'),
            param($p.'tracking.auto_trace'),
            param($p.'tracking.exclude'),
            param($p.'tracking.capture_payload'),
            param($p.'tracking.capture_handler_results'),
            param($p.'transports.auto_trace'),
        ]);

    $services->set($p.'diagnostics', TrackingDiagnostics::class)->public();

    // transport boundary: diagnostics and transport redaction of the label and tags stamps
    $services->set($p.'transport.diagnostics', TransportDiagnostics::class)
        ->public()
        ->args([service('logger')->ignoreOnInvalid()])
        ->tag('monolog.logger', ['channel' => 'messenger_insight']);
    $services->set($p.'transport.redaction', TransportRedaction::class)
        ->args([service($p.'redaction'), service($p.'limits'), service($p.'transport.diagnostics')]);

    // read services: flows from lean journal projections and the capability report for the
    // later Doctor; the compile-time facts come from the StampPolicyPass and the
    // InboxObservationPass
    $services->set($p.'flow_resolver', FlowResolver::class)
        ->public()
        ->args([
            service($p.'journal.connection'),
            param($p.'flow.max_nodes'),
            param($p.'flow.max_depth'),
        ]);
    $services->alias(FlowResolver::class, $p.'flow_resolver');
    $services->set($p.'integration_diagnostics', IntegrationDiagnostics::class)
        ->public()
        ->args([
            param($p.'identity_stamps'),
            service($p.'inbox.diagnostics'),
            param($p.'transports.effective'),
            param($p.'transports.serializers'),
            service($p.'transport.diagnostics'),
            param($p.'scheduler.status'),
            service($p.'scheduler.diagnostics')->nullOnInvalid(),
        ]);

    $services->set($p.'journal.circuit_breaker', CircuitBreaker::class)
        ->args([param($p.'journal.breaker_enabled'), param($p.'journal.breaker_threshold'), param($p.'journal.breaker_cooldown')]);

    $services->set($p.'journal.recorder', ExecutionRecorder::class)
        ->args([
            service($p.'journal.connection'),
            service($p.'journal.circuit_breaker'),
            param($p.'journal.retry_enabled'),
            param($p.'journal.max_retries'),
            service('logger')->ignoreOnInvalid(),
        ])
        ->tag('monolog.logger', ['channel' => 'messenger_insight'])
        ->public();

    $services->set($p.'finisher', ExecutionFinisher::class)
        ->args([
            service($p.'journal.recorder'),
            service($p.'capture'),
            service($p.'diagnostics'),
            service('event_dispatcher')->ignoreOnInvalid(),
            param($p.'application_version'),
            service('logger')->ignoreOnInvalid(),
        ])
        ->tag('monolog.logger', ['channel' => 'messenger_insight']);

    $services->set($p.'context_store', ContextStore::class)
        ->tag('kernel.reset', ['method' => 'reset'])
        ->public();

    $services->set($p.'transaction_levels', TransactionLevels::class)
        ->args([service('doctrine')->ignoreOnInvalid(), [param($p.'journal.connection')]]);

    $services->set($p.'sync_completion', SyncCompletion::class)
        ->args([service($p.'context_store'), service($p.'finisher'), service($p.'transaction_levels'), param($p.'tracking.capture_memory')]);

    $services->set($p.'report_channel', ExecutionReportChannel::class)
        ->args([service($p.'tracking.report_cache_pool'), param($p.'tracking.report_ttl'), 300, param($p.'tracking.report_max_bytes'), service($p.'limits')])
        ->public();

    $services->set($p.'worker_identity', WorkerIdentity::class);

    // native placement via the messenger.middleware tag on all buses [tech-decisions/TD-029]: no reordering of other
    // middleware
    $services->set($p.'dispatch_middleware', DispatchMiddleware::class)
        ->args([
            service($p.'policy'),
            service($p.'context_store'),
            service($p.'sync_completion'),
            service($p.'transaction_levels'),
            service($p.'report_channel'),
            service($p.'journal.recorder'),
            service($p.'diagnostics'),
            param($p.'tracking.report_max_bytes'),
            param($p.'tracking.capture_memory'),
            service('logger')->ignoreOnInvalid(),
            service($p.'scheduler.run_ids')->nullOnInvalid(),
        ])
        ->tag('monolog.logger', ['channel' => 'messenger_insight'])
        ->tag('messenger.middleware', ['bus' => '*', 'before' => 'failed_message_processing_middleware']);

    // all native middleware between send_message and handle_message are listed in native order (send_message, inbox,
    // chain): a shorter list would pull "chain" in front of "inbox" (observed in the native wiring); missing targets
    // are ignored
    $services->set($p.'tracking_middleware', TrackingMiddleware::class)
        ->args([
            service($p.'policy'),
            service($p.'context_store'),
            service($p.'transaction_levels'),
            service($p.'metadata'),
            service($p.'capture'),
        ])
        ->tag('messenger.middleware', ['bus' => '*', 'after' => ['send_message', 'inbox', 'chain'], 'before' => 'handle_message']);

    $services->set($p.'tracking_listener', TrackingListener::class)
        ->args([
            service($p.'policy'),
            service($p.'context_store'),
            service($p.'finisher'),
            service($p.'sync_completion'),
            service($p.'report_channel'),
            service($p.'capture'),
            service($p.'worker_identity'),
            service($p.'diagnostics'),
            param($p.'tracking.capture_memory'),
            service($p.'transport.redaction'),
            service($p.'metadata'),
        ])
        ->tag('kernel.event_subscriber');

    // public read services, independent of the backend [tech-decisions/TD-091]
    $services->set($p.'read.keyset_cursor', KeysetCursor::class)
        ->args([param('kernel.secret')]);
    $services->set($p.'read.executions', ExecutionRepository::class)
        ->args([service($p.'journal.connection'), service($p.'read.keyset_cursor')]);
    $services->alias(ExecutionRepository::class, $p.'read.executions');
    $services->set($p.'statistics.provider', StatisticsProvider::class)
        ->args([service($p.'journal.connection')]);
    $services->alias(StatisticsProvider::class, $p.'statistics.provider');
    // the keyset audit list, also for the audit export and direct callers
    $services->set($p.'read.audit', AuditLog::class)
        ->args([service($p.'journal.connection'), service($p.'read.keyset_cursor')]);
    $services->alias(AuditLog::class, $p.'read.audit');
};
