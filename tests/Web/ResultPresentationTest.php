<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Tests\Web;

use Twig\Environment;
use Vivace\MessengerInsightBundle\Action\ActionResult;
use Vivace\MessengerInsightBundle\Action\ActionStatus;
use Vivace\MessengerInsightBundle\Action\BatchItem;
use Vivace\MessengerInsightBundle\Action\BatchResult;
use Vivace\MessengerInsightBundle\Backend\View\ResultView;
use Vivace\MessengerInsightBundle\Tests\Support\InsightTestCase;

/**
 * The shared result template: success, partial success, failure, unknown and not processed; duplicate_possible and a
 * pending audit explained; mutation result and audit status separately; only reason codes and allow-listed details,
 * never the text of an exception.
 *
 * Proves [test-plan/TM-70]
 */
final class ResultPresentationTest extends InsightTestCase
{
    public function testPartialUnknownDuplicateAndPendingAreExplained(): void
    {
        $this->bootApp(['backend' => true]);
        $batch = new BatchResult(ActionStatus::Partial, 'partial', 'retry', 'failed', 'a-1', 'partial', 3, ['7'], [
            new BatchItem('7', new ActionResult(ActionStatus::Success, 'redispatched')),
            new BatchItem('8', new ActionResult(ActionStatus::Unknown, 'dispatch_unconfirmed', duplicatePossible: true)),
            new BatchItem('9', new ActionResult(ActionStatus::NotProcessed, 'not_processed')),
        ], ['success' => 1, 'unknown' => 1, 'not_processed' => 1], 'lock_lost');
        $html = $this->render([ResultView::batch('retry', 'failed', $batch)]);
        self::assertStringContainsString('Nur ein Teil der Elemente wurde bearbeitet', $html, 'partial explained');
        self::assertStringContainsString('Duplikat möglich', $html);
        self::assertStringContainsString('möglicherweise doppelt versendet', $html);
        self::assertStringContainsString('nicht bearbeitet', $html, 'not processed items named');
        self::assertStringContainsString('3 angefordert', $html);
        self::assertStringContainsString('1 Duplikate entfernt', $html);

        $unknown = ResultView::action('remove', 'failed', new ActionResult(ActionStatus::Unknown, 'removal_unconfirmed', 'a-2', 'pending', false, ['error_class' => 'RuntimeException', 'message' => 'secret exception text']));
        $html = $this->render([$unknown]);
        self::assertStringContainsString('liess sich nicht feststellen', $html, 'unknown: check before repeating');
        self::assertStringContainsString('bleibt als unvollständig erkennbar', $html, 'pending audit');
        self::assertStringContainsString('RuntimeException', $html, 'allow-listed detail');
        self::assertStringNotContainsString('secret exception text', $html, 'no exception text');

        $refused = ResultView::action('execution_delete', 'x', new ActionResult(ActionStatus::Failed, 'audit_unavailable'));
        $html = $this->render([$refused]);
        self::assertStringContainsString('kein Audit-Eintrag (nichts wurde geändert)', $html, 'mutation and audit separately');
        $foreign = ResultView::action('retry', 'failed', new ActionResult(ActionStatus::Failed, 'a_new_reason_code'));
        self::assertStringContainsString('a_new_reason_code', $this->render([$foreign]), 'an unknown code is shown as is, no translation key');
        self::assertStringNotContainsString('reason.a_new_reason_code', $this->render([$foreign]));
    }

    /**
     * @param list<array<string, mixed>> $results
     */
    private function render(array $results): string
    {
        $twig = $this->service('twig');
        \assert($twig instanceof Environment);

        return $twig->render('@VivaceMessengerInsight/partials/result.html.twig', ['results' => $results]);
    }
}
