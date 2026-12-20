<?php

namespace App\Services;

use App\Models\AppNotification;

/**
 * Wording shown by the system when the app is closed.
 *
 * Push notifications are visible on the lock screen, so they never contain
 * the care service, names, addresses, prices or message contents.
 */
class PushNotificationText
{
    private const BODIES = [
        'fr' => 'Ouvrez l\'application pour voir les détails.',
        'ar' => 'افتح التطبيق للاطلاع على التفاصيل.',
        'en' => 'Open the app to see the details.',
    ];

    private const DEFAULT_TITLES = [
        'fr' => 'Nouvelle notification',
        'ar' => 'إشعار جديد',
        'en' => 'New notification',
    ];

    private const URGENT_REQUEST_TITLES = [
        'fr' => 'Nouvelle demande urgente',
        'ar' => 'طلب عاجل جديد',
        'en' => 'New urgent request',
    ];

    private const TITLES = [
        AppNotification::TYPE_NEW_CARE_REQUEST => [
            'fr' => 'Nouvelle demande',
            'ar' => 'طلب جديد',
            'en' => 'New request',
        ],
        AppNotification::TYPE_OFFER_RECEIVED => [
            'fr' => 'Nouvelle offre reçue',
            'ar' => 'تلقيت عرضًا جديدًا',
            'en' => 'New offer received',
        ],
        AppNotification::TYPE_OFFER_ACCEPTED => [
            'fr' => 'Votre offre a été acceptée',
            'ar' => 'تم قبول عرضك',
            'en' => 'Your offer was accepted',
        ],
        AppNotification::TYPE_OFFER_REFUSED => [
            'fr' => 'Votre offre a été refusée',
            'ar' => 'تم رفض عرضك',
            'en' => 'Your offer was declined',
        ],
        AppNotification::TYPE_OFFER_NOT_SELECTED => [
            'fr' => 'Votre offre n\'a pas été retenue',
            'ar' => 'لم يتم اختيار عرضك',
            'en' => 'Your offer was not selected',
        ],
        AppNotification::TYPE_CARE_REQUEST_CANCELLED => [
            'fr' => 'Demande annulée',
            'ar' => 'تم إلغاء الطلب',
            'en' => 'Request cancelled',
        ],
        AppNotification::TYPE_CARE_REQUEST_NO_OFFERS => [
            'fr' => 'Aucune offre reçue pour le moment',
            'ar' => 'لم يتم تلقي أي عرض بعد',
            'en' => 'No offers received yet',
        ],
        AppNotification::TYPE_VISIT_STARTED => [
            'fr' => 'La visite a commencé',
            'ar' => 'بدأت الزيارة',
            'en' => 'The visit has started',
        ],
        AppNotification::TYPE_VISIT_COMPLETED => [
            'fr' => 'La visite est terminée',
            'ar' => 'انتهت الزيارة',
            'en' => 'The visit is complete',
        ],
        AppNotification::TYPE_VISIT_CANCELLED => [
            'fr' => 'La visite a été annulée',
            'ar' => 'تم إلغاء الزيارة',
            'en' => 'The visit was cancelled',
        ],
        AppNotification::TYPE_MESSAGE => [
            'fr' => 'Nouveau message',
            'ar' => 'رسالة جديدة',
            'en' => 'New message',
        ],
    ];

    /**
     * @return array{title: string, body: string}
     */
    public static function for(AppNotification $notification, string $locale): array
    {
        $isUrgentRequest = $notification->type === AppNotification::TYPE_NEW_CARE_REQUEST
            && ($notification->data['urgent'] ?? false) === true;

        $titles = $isUrgentRequest
            ? self::URGENT_REQUEST_TITLES
            : (self::TITLES[$notification->type] ?? self::DEFAULT_TITLES);

        return [
            'title' => $titles[$locale] ?? $titles['fr'],
            'body' => self::BODIES[$locale] ?? self::BODIES['fr'],
        ];
    }
}
