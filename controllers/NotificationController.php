<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\Notification;

final class NotificationController extends Controller
{
    /** GET /api/notifications?unread=1&type=&page=&per_page= */
    public function index(Request $request): Response
    {
        [$page, $perPage, $offset] = $this->pagination($request, 20);
        $unread = in_array($request->query('unread'), ['1', 'true'], true);
        $type = $request->query('type');

        $model = new Notification();
        [$rows, $total] = $model->paginate($request->userId(), $unread, $type ?: null, $perPage, $offset);

        $meta = $this->paginationMeta($page, $perPage, $total) + ['unread' => $model->unreadCount($request->userId())];
        return Response::json(array_map([Notification::class, 'present'], $rows), 200, null, $meta);
    }

    /** GET /api/notifications/unread-count */
    public function unreadCount(Request $request): Response
    {
        return Response::json(['count' => (new Notification())->unreadCount($request->userId())]);
    }

    /** PUT /api/notifications/{id}/read */
    public function markRead(Request $request): Response
    {
        $model = new Notification();
        $id = $request->intParam('id');
        if (!$model->exists($id, $request->userId())) {
            throw HttpException::notFound('Уведомление не найдено');
        }
        $model->markRead($id, $request->userId());
        return Response::json(['unread' => $model->unreadCount($request->userId())]);
    }

    /** PUT /api/notifications/read-all */
    public function markAllRead(Request $request): Response
    {
        $model = new Notification();
        $updated = $model->markAllRead($request->userId());
        return Response::json(['updated' => $updated, 'unread' => 0], 200, 'Все уведомления прочитаны');
    }

    /** DELETE /api/notifications/{id} */
    public function destroy(Request $request): Response
    {
        $model = new Notification();
        if ($model->delete($request->intParam('id'), $request->userId()) === 0) {
            throw HttpException::notFound('Уведомление не найдено');
        }
        return Response::json(['unread' => $model->unreadCount($request->userId())], 200, 'Уведомление удалено');
    }
}
