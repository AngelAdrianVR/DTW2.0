<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Bandeja de la campana del navbar.
 *
 * No hay una vista de notificaciones a propósito: el panel de la campana pide
 * el feed por JSON, marca leídas y borra. Todo se limita a las notificaciones
 * del usuario autenticado, así que nadie puede leer ni borrar las de otro.
 */
class NotificationController extends Controller
{
    /** Cuántos avisos se listan en el panel de la campana. */
    private const FEED_LIMIT = 15;

    /**
     * GET /notificaciones — últimos avisos + cuántos quedan sin leer.
     */
    public function feed(Request $request)
    {
        $user = $request->user();

        $items = $user->notifications()
            ->latest()
            ->limit(self::FEED_LIMIT)
            ->get()
            ->map(fn (DatabaseNotification $notification) => $this->payload($notification))
            ->values();

        return response()->json([
            'items' => $items,
            'unread' => $user->unreadNotifications()->count(),
        ]);
    }

    /**
     * PATCH /notificaciones/{id} — el usuario hizo clic en el aviso.
     */
    public function read(Request $request, string $id)
    {
        $notification = $this->find($request, $id);
        $notification->markAsRead();

        return response()->json([
            'id' => $notification->getKey(),
            'url' => $notification->data['url'] ?? null,
            'unread' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    /**
     * POST /notificaciones/leer-todas
     */
    public function readAll(Request $request)
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['unread' => 0]);
    }

    /**
     * DELETE /notificaciones/{id} — quitar un aviso del panel.
     */
    public function destroy(Request $request, string $id)
    {
        $notification = $this->find($request, $id);
        $notification->delete();

        return response()->json([
            'id' => $id,
            'unread' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    /**
     * DELETE /notificaciones — vaciar la campana completa.
     */
    public function clear(Request $request)
    {
        $deleted = $request->user()->notifications()->delete();

        return response()->json([
            'deleted' => $deleted,
            'unread' => 0,
        ]);
    }

    /**
     * Busca el aviso entre los del usuario: el de otro simplemente no existe.
     */
    private function find(Request $request, string $id): DatabaseNotification
    {
        $notification = $request->user()->notifications()->find($id);

        abort_if($notification === null, 404, 'Ese aviso no existe en tu bandeja.');

        return $notification;
    }

    /**
     * Forma en la que la campana consume un aviso.
     *
     * @return array<string, mixed>
     */
    private function payload(DatabaseNotification $notification): array
    {
        $data = $notification->data ?? [];

        return [
            'id' => $notification->getKey(),
            'kind' => $data['kind'] ?? 'generic',
            'title' => $data['title'] ?? 'Notificación',
            'message' => $data['message'] ?? '',
            'quote_id' => $data['quote_id'] ?? null,
            'quote_code' => $data['quote_code'] ?? null,
            // Los avisos de renovación de hosting (F2-3) no son de una
            // cotización: traen su propio hosting y proveedor.
            'hosting_id' => $data['hosting_id'] ?? null,
            'provider' => $data['provider'] ?? null,
            'client' => $data['client'] ?? null,
            'amount' => $data['amount'] ?? null,
            'url' => $data['url'] ?? null,
            'read' => $notification->read_at !== null,
            'created_at' => $notification->created_at?->toIso8601String(),
        ];
    }
}
