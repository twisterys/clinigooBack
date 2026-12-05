<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $isApproved ? 'Candidature validée' : 'Mise à jour de votre candidature' }} — Clinigoo</title>
</head>
<body style="margin:0;padding:0;background-color:#f4f7fa;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1f2937;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f4f7fa;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background-color:#ffffff;border-radius:16px;overflow:hidden;box-shadow:0 4px 16px rgba(0,0,0,0.06);">
                    <!-- Header -->
                    @php
                        $logoPath = public_path('logo-email.png');
                        $logoSrc = isset($message) && file_exists($logoPath)
                            ? $message->embed($logoPath)
                            : asset('logo-email.png');
                    @endphp
                    <tr>
                        <td style="background:{{ $isApproved ? 'linear-gradient(135deg,#047857 0%,#059669 55%,#10b981 100%)' : 'linear-gradient(135deg,#007796 0%,#0089a8 55%,#00a8cc 100%)' }};padding:28px 36px;text-align:left;">
                            <div style="display:inline-block;background-color:#ffffff;padding:8px 14px;border-radius:12px;box-shadow:0 2px 8px rgba(0,0,0,0.08);">
                                <img src="{{ $logoSrc }}" alt="Clinigoo" height="36" style="display:block;height:36px;width:auto;border:0;">
                            </div>
                            <div style="margin-top:12px;font-size:13px;color:#e0f7fa;font-weight:500;">
                                {{ $isApproved ? 'Validation de votre candidature professionnelle' : 'Décision concernant votre candidature professionnelle' }}
                            </div>
                        </td>
                    </tr>

                    <!-- Body -->
                    <tr>
                        <td style="padding:36px;">
                            <h1 style="margin:0 0 14px 0;font-size:20px;font-weight:700;color:#111827;">
                                Bonjour {{ $recipientName }},
                            </h1>

                            @if($isApproved)
                                <p style="margin:0 0 22px 0;font-size:15px;line-height:1.6;color:#4b5563;">
                                    Félicitations ! Votre candidature en tant que <strong>{{ $professionName }}</strong> sur <strong>Clinigoo</strong> a été officiellement <strong>validée</strong> par notre équipe administrative.
                                </p>

                                <!-- Approved Box -->
                                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#ecfdf5;border:1px solid #a7f3d0;border-radius:12px;margin-bottom:24px;">
                                    <tr>
                                        <td style="padding:20px 22px;">
                                            <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.6px;color:#047857;margin-bottom:8px;">
                                                Prochaines étapes
                                            </div>
                                            <div style="font-size:14px;line-height:1.6;color:#065f46;">
                                                1. Connectez-vous à votre application <strong>Clinigoo Pro</strong>.<br>
                                                2. Choisissez votre <strong>formule d'abonnement</strong> adaptée à votre activité.<br>
                                                3. Commencez immédiatement à recevoir et accepter des demandes de soins à domicile.
                                            </div>
                                        </td>
                                    </tr>
                                </table>
                            @else
                                <p style="margin:0 0 22px 0;font-size:15px;line-height:1.6;color:#4b5563;">
                                    Après examen attentif de votre dossier de candidature (<strong>{{ $professionName }}</strong>), notre équipe administrative n'a malheureusement pas pu valider votre compte en l'état.
                                </p>

                                <!-- Rejected Box -->
                                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#fef2f2;border:1px solid #fecaca;border-radius:12px;margin-bottom:24px;">
                                    <tr>
                                        <td style="padding:18px 22px;">
                                            <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.6px;color:#b91c1c;margin-bottom:8px;">
                                                Motif de la décision
                                            </div>
                                            <div style="font-size:14px;line-height:1.6;color:#7f1d1d;">
                                                {{ $rejectionReason ?: 'Certains éléments de votre dossier nécessitent une correction.' }}
                                            </div>
                                        </td>
                                    </tr>
                                </table>

                                <p style="margin:0 0 22px 0;font-size:14px;line-height:1.6;color:#4b5563;">
                                    Vous pouvez vous connecter à votre espace professionnel pour consulter les détails de votre dossier et soumettre les pièces manquantes ou corrigées.
                                </p>
                            @endif

                            <!-- Summary Card -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;margin-bottom:24px;">
                                <tr>
                                    <td style="padding:18px 22px;">
                                        <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.6px;color:#0089a8;margin-bottom:10px;">
                                            Récapitulatif du dossier
                                        </div>
                                        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="font-size:13px;color:#374151;">
                                            <tr>
                                                <td style="padding:4px 0;color:#6b7280;width:40%;">Profession</td>
                                                <td style="padding:4px 0;font-weight:600;color:#111827;">{{ $professionName }}</td>
                                            </tr>
                                            <tr>
                                                <td style="padding:4px 0;color:#6b7280;">Statut du compte</td>
                                                <td style="padding:4px 0;font-weight:700;color:{{ $isApproved ? '#047857' : '#b91c1c' }};">
                                                    {{ $isApproved ? 'Validé' : 'Refusé' }}
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>

                            <!-- CTA Button -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin-bottom:24px;">
                                <tr>
                                    <td align="center">
                                        <a href="{{ $portalUrl }}" style="display:inline-block;background-color:{{ $isApproved ? '#059669' : '#00a8cc' }};color:#ffffff;font-size:15px;font-weight:700;text-decoration:none;padding:14px 28px;border-radius:10px;">
                                            {{ $isApproved ? 'Accéder à mon espace Clinigoo Pro' : 'Consulter mon dossier' }}
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin:0;font-size:14px;color:#4b5563;">
                                Cordialement,<br>
                                <strong style="color:#111827;">L'équipe Clinigoo Maroc</strong>
                            </p>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td style="background-color:#f8fafc;border-top:1px solid #e5e7eb;padding:20px 36px;text-align:center;font-size:12px;color:#6b7280;">
                            Besoin d'aide ? Contactez-nous à
                            <a href="mailto:support@clinigoo.ma" style="color:#0089a8;text-decoration:none;font-weight:600;">support@clinigoo.ma</a>
                            <div style="margin-top:6px;color:#9ca3af;">
                                © {{ date('Y') }} Clinigoo Santé Maroc. Tous droits réservés.
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
