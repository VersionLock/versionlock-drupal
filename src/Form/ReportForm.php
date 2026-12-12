<?php

declare(strict_types=1);

namespace Drupal\versionlock\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\versionlock\Collector;
use Drupal\versionlock\Reporter;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The report at /admin/reports/versionlock.
 *
 * It shows what is sent, and what VersionLock found.
 */
final class ReportForm extends FormBase {

  /**
   * The reporter.
   *
   * @var \Drupal\versionlock\Reporter
   */
  private Reporter $reporter;

  /**
   * The collector.
   *
   * @var \Drupal\versionlock\Collector
   */
  private Collector $collector;

  /**
   * The date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  private DateFormatterInterface $dateFormatter;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = new static();
    $form->reporter = $container->get(Reporter::class);
    $form->collector = $container->get(Collector::class);
    $form->dateFormatter = $container->get('date.formatter');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'versionlock_report';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $this->collector->noteWebServer($this->getRequest()->server->get('SERVER_SOFTWARE'));
    $this->reporter->refresh();
    $status = $this->reporter->status();
    $form['#cache']['max-age'] = 0;

    $token = $this->reporter->token();
    $payload = $this->collector->payload();
    $form['setup'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('What this site sends'),
      '#items' => [
        $this->t('To: @endpoint', ['@endpoint' => $this->reporter->endpoint()]),
        $token ? $this->t('Token: …@tail', ['@tail' => substr($token, -4)]) : $this->t('Token: none. Add it to settings.php as @setting.', ['@setting' => '$settings[\'versionlock\'][\'token\']']),
        $this->t('Files: @files', ['@files' => implode(', ', array_column($payload['files'], 'path')) ?: $this->t('none found')]),
        $payload['packages'] ? $this->t('@n installed projects (no composer.lock found)', ['@n' => count($payload['packages'])]) : '',
        $this->t('Runtime: @runtime', ['@runtime' => implode(', ', array_map(static fn($r) => $r['product'] . ' ' . $r['version'], $payload['runtime']))]),
        $this->t('Platform: Drupal @version', ['@version' => $payload['platform']['version']]),
      ],
    ];

    $last = [];
    $last[] = $status['last_sent_at']
      ? $this->t('Last sent @ago ago.', ['@ago' => $this->dateFormatter->formatTimeDiffSince($status['last_sent_at'])])
      : $this->t('Nothing sent yet.');
    if ($status['error']) {
      $last[] = $this->t('Last attempt failed: @code: @message', [
        '@code' => $status['error']['code'],
        '@message' => $status['error']['message'],
      ]);
    }
    $result = $status['result'] ?? NULL;
    if ($result) {
      $last[] = $this->t('Result: @status', ['@status' => $result['status']]);
      if (isset($result['package_count'])) {
        $last[] = $this->t('@n packages, @u with a version that cannot be compared', [
          '@n' => $result['package_count'],
          '@u' => $result['unknown_versions'],
        ]);
      }
    }
    $form['last'] = ['#theme' => 'item_list', '#title' => $this->t('Last report'), '#items' => $last];

    if (!empty($result['findings'])) {
      $f = $result['findings'];
      $rows = [];
      foreach ($result['top'] ?? [] as $t) {
        $rows[] = [
          $t['severity'],
          $t['url'] ? ['data' => ['#type' => 'link', '#title' => $t['advisory_id'], '#url' => Url::fromUri($t['url'])]] : $t['advisory_id'],
          $t['summary'],
          $t['name'] . ' ' . implode(', ', $t['versions']),
          $t['fixed_in'] ? implode(', ', $t['fixed_in']) : $this->t('no fix yet'),
        ];
      }
      $form['findings'] = [
        '#type' => 'table',
        '#caption' => $this->t('Open vulnerabilities: @c critical, @h high, @m medium, @l low', [
          '@c' => $f['critical'] ?? 0, '@h' => $f['high'] ?? 0, '@m' => $f['medium'] ?? 0, '@l' => $f['low'] ?? 0,
        ]),
        '#header' => [
          $this->t('Severity'),
          $this->t('Advisory'),
          $this->t('Summary'),
          $this->t('Installed'),
          $this->t('Fixed in'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('None.'),
      ];
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['send'] = [
      '#type' => 'submit',
      '#value' => $this->t('Send now'),
      '#disabled' => $token === NULL,
    ];
    $form['actions']['refresh'] = [
      '#type' => 'submit',
      '#value' => $this->t('Fetch the result'),
      '#submit' => ['::refresh'],
      '#disabled' => empty($status['snapshot_id']),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $response = $this->reporter->send();
    if ($response?->ok()) {
      $this->messenger()->addStatus($this->t('Sent. VersionLock usually has the result within seconds: reload this page or fetch it with the button below.'));
    }
    else {
      $this->messenger()->addError($this->t('Not sent: @code: @message', [
        '@code' => $response?->errorCode,
        '@message' => $response?->errorMessage,
      ]));
    }
  }

  /**
   * Submit handler: fetches the result.
   */
  public function refresh(array &$form, FormStateInterface $form_state): void {
    $this->reporter->refresh();
  }

}
