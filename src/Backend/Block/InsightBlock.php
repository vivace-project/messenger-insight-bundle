<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\MessengerInsightBundle\Backend\Block;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Twig\Environment;
use Vivace\BlockBundle\Block\BlockContextInterface;
use Vivace\BlockBundle\Block\Service\AbstractBlockService;
use Vivace\MessengerInsightBundle\Backend\Security\InsightRoles;
use Vivace\MessengerInsightBundle\Backend\Security\Permissions;
use Vivace\MessengerInsightBundle\Read\LiveData;

/**
 * Base of the four reusable blocks of the dashboard: the same read services, snapshots and fragment templates as the own
 * dashboard; the live refresh uses the same fragment routes with their role check. Without the view right the block
 * renders nothing (the application dashboard stays usable).
 *
 * @internal
 */
abstract class InsightBlock extends AbstractBlockService
{
    public function __construct(
        Environment $twig,
        private readonly Permissions $permissions,
        private readonly LiveData $live,
    ) {
        parent::__construct($twig);
    }

    /**
     * The fragment section the block shows.
     */
    abstract protected function section(): string;

    public function configureSettings(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['refresh' => true]);
        $resolver->setAllowedTypes('refresh', 'bool');
    }

    public function execute(BlockContextInterface $blockContext, ?Response $response = null): Response
    {
        $response ??= new Response();
        if (!$this->permissions->granted(InsightRoles::VIEW)) {
            return $response->setContent('');
        }
        $section = $this->section();
        // the block of a missing optional integration renders nothing, like its page and fragment do not exist
        if (('workers' === $section && !$this->live->hasWorkers()) || ('transports' === $section && !$this->live->hasTransports())) {
            return $response->setContent('');
        }
        $data = [
            'block' => $blockContext->getBlock(),
            'settings' => $blockContext->getSettings(),
            'section' => $section,
            'can_list' => $this->permissions->granted(InsightRoles::EXECUTION_LIST),
            'can_view' => $this->permissions->granted(InsightRoles::EXECUTION_VIEW),
            'has_transports' => $this->live->hasTransports(),
            'has_workers' => $this->live->hasWorkers(),
            'now' => new \DateTimeImmutable(),
        ];
        try {
            if ('kpis' === $section) {
                $data['transports'] = $this->live->transports(); // the count boxes of the key figures
            }
            $data[$section] = match ($section) {
                'kpis' => $this->live->kpis(),
                'workers' => ['ok' => true, 'value' => $this->live->workers()],
                'transports' => $this->live->transports(),
                default => $this->live->latest(true),
            };
        } catch (\Throwable) {
            // a failing source is shown as unavailable, never as empty
            $data['transports'] ??= ['enabled' => false, 'transports' => [], 'regular' => [], 'failure' => [], 'without_count' => [], 'registry_complete' => false];
            $data[$section] = match ($section) {
                'workers' => ['ok' => false, 'value' => null],
                'transports' => $data['transports'],
                default => \Vivace\MessengerInsightBundle\Statistics\Snapshot::empty(\Vivace\MessengerInsightBundle\Statistics\Snapshot::UNAVAILABLE, null, false, 'query_failed'),
            };
        }
        $response = $this->renderResponse('@VivaceMessengerInsight/block/block.html.twig', $data, $response);
        $response->setPrivate();

        return $response;
    }
}
