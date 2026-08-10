<?php

namespace BayWaReLusy\SymfonyConsole;

use DateTime;
use DateTimeInterface;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @author Thorsten Schmitz
 * @copyright (c) 2026, Thorsten Schmitz
 */
abstract class AbstractCommand extends Command
{
    public const ANNOTATION_POD_DELETION_COST = 'controller.kubernetes.io/pod-deletion-cost';

    protected string $k8sTokenFile     = '/var/run/secrets/kubernetes.io/serviceaccount/token';
    protected string $k8sNamespaceFile = '/var/run/secrets/kubernetes.io/serviceaccount/namespace';
    protected string $k8sCaCertFile    = '/var/run/secrets/kubernetes.io/serviceaccount/ca.crt';

    /**
     * Set the pod deletion cost annotation on the running Kubernetes pod.
     *
     * @param int $cost
     * @param OutputInterface|null $output
     * @param ClientInterface|null $client
     * @return bool
     */
    public function setPodDeletionCost(
        int $cost,
        ?OutputInterface $output = null,
        ?ClientInterface $client = null
    ): bool {
        $tokenFile     = $this->k8sTokenFile;
        $namespaceFile = $this->k8sNamespaceFile;
        $caCertFile    = $this->k8sCaCertFile;

        if (!file_exists($tokenFile) || !is_readable($tokenFile)) {
            $output?->writeln(
                sprintf(
                    '[%s] Service account token file missing or unreadable, skipping pod deletion cost',
                    (new DateTime())->format(DateTimeInterface::RFC3339)
                )
            );
            return false;
        }

        $tokenContent = file_get_contents($tokenFile);
        if ($tokenContent === false) {
            $output?->writeln(
                sprintf(
                    '<error>[%s] Failed to read service account token</error>',
                    (new DateTime())->format(DateTimeInterface::RFC3339)
                )
            );
            return false;
        }

        $token = trim($tokenContent);
        if ($token === '') {
            $output?->writeln(
                sprintf(
                    '<error>[%s] Service account token is empty</error>',
                    (new DateTime())->format(DateTimeInterface::RFC3339)
                )
            );
            return false;
        }

        $namespace = 'default';
        if (file_exists($namespaceFile) && is_readable($namespaceFile)) {
            $nsContent = file_get_contents($namespaceFile);
            if ($nsContent !== false && trim($nsContent) !== '') {
                $namespace = trim($nsContent);
            }
        } else {
            $envNs = getenv('POD_NAMESPACE');
            if ($envNs !== false && $envNs !== '') {
                $namespace = $envNs;
            }
        }

        $podName = getenv('POD_NAME') ?: getenv('HOSTNAME') ?: gethostname();
        if ($podName === false || $podName === '') {
            $output?->writeln(
                sprintf(
                    '<error>[%s] Pod name could not be determined</error>',
                    (new DateTime())->format(DateTimeInterface::RFC3339)
                )
            );
            return false;
        }

        $k8sHost = getenv('KUBERNETES_SERVICE_HOST') ?: 'kubernetes.default.svc';
        $k8sPort = getenv('KUBERNETES_SERVICE_PORT') ?: '443';
        $baseUrl = sprintf('https://%s:%s', $k8sHost, $k8sPort);

        if ($client === null) {
            $clientOptions = [
                'base_uri' => $baseUrl,
            ];

            if (file_exists($caCertFile)) {
                $clientOptions['verify'] = $caCertFile;
            } else {
                $clientOptions['verify'] = false;
            }

            $client = new Client($clientOptions);
        }

        try {
            $response = $client->request(
                'PATCH',
                sprintf('/api/v1/namespaces/%s/pods/%s', $namespace, $podName),
                [
                    'headers' => [
                        'Authorization' => sprintf('Bearer %s', $token),
                        'Content-Type'  => 'application/strategic-merge-patch+json',
                    ],
                    'json' => [
                        'metadata' => [
                            'annotations' => [
                                self::ANNOTATION_POD_DELETION_COST => (string) $cost,
                            ],
                        ],
                    ],
                ]
            );

            $statusCode = $response->getStatusCode();
            if ($statusCode >= 200 && $statusCode < 300) {
                $output?->writeln(
                    sprintf(
                        '<info>[%s] Pod deletion cost set to %d</info>',
                        (new DateTime())->format(DateTimeInterface::RFC3339),
                        $cost
                    )
                );
                return true;
            }

            $output?->writeln(
                sprintf(
                    '<error>[%s] Failed to set pod deletion cost to %d (HTTP %d)</error>',
                    (new DateTime())->format(DateTimeInterface::RFC3339),
                    $cost,
                    $statusCode
                )
            );
            return false;
        } catch (GuzzleException $e) {
            $output?->writeln(
                sprintf(
                    '<error>[%s] Exception while setting pod deletion cost: %s</error>',
                    (new DateTime())->format(DateTimeInterface::RFC3339),
                    $e->getMessage()
                )
            );
            return false;
        }
    }
}
