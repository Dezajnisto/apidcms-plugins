<?php
/**
 * Админка «Новости одной строкой»: что вышло, когда был прогон, кнопка
 * «Обновить сейчас» и удаление строки.
 */

namespace Plugins\Newsline;

class AdminNewslineController extends \Admin\BaseController
{
    private Settings $settings;
    private Store $store;

    public function __construct($app)
    {
        parent::__construct($app);
        $this->settings = new Settings();
        $this->store = new Store($this->db, $this->settings);
    }

    public function index(): void
    {
        $rows = $this->store->query(['page' => 1, 'per_page' => 50]);
        $items = [];
        foreach ($rows['items'] as $row) {
            $item = Store::present($row, $this->settings);
            $item['title_orig'] = (string) ($row['title_orig'] ?? '');
            $item['created_at'] = (string) ($row['created_at'] ?? '');
            $items[] = $item;
        }

        $writer = new Writer($this->db, $this->settings);

        $this->render('@newsline/admin/index.html.twig', [
            'title' => 'Новости одной строкой',
            'items' => $items,
            'total' => $rows['total'],
            'last_run' => $this->store->lastRun(),
            'runs' => $this->store->runs(8),
            'ai_ready' => $writer->ready(),
            'feeds' => $this->settings->feeds(),
            'page_url' => $this->settings->pageUrl(),
            'retention_days' => $this->settings->int('retention_days', 30),
        ]);
    }

    /** Прогон по кнопке: тот же Runner, что и у cron. */
    public function run(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('/newsline');
            return;
        }

        @set_time_limit(180);

        try {
            $runner = new Runner($this->db, $this->settings);
            $result = $runner->run();
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }

        if (empty($result['ok'])) {
            $this->setFlash('error', 'Прогон не удался: ' . (string) ($result['error'] ?? 'неизвестная ошибка'));
        } else {
            $published = (int) ($result['published'] ?? 0);
            $candidates = (int) ($result['candidates'] ?? 0);
            $text = 'Прогон готов: просмотрено ' . $candidates . ', новых строк ' . $published;
            if (!empty($result['note'])) {
                $text .= ' (' . $result['note'] . ')';
            }
            $this->setFlash('success', $text);
        }

        $this->redirect('/newsline');
    }

    public function delete(string $id = ''): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->redirect('/newsline');
            return;
        }

        $this->store->delete((int) $id);
        $this->setFlash('success', 'Строка удалена');
        $this->redirect('/newsline');
    }
}
