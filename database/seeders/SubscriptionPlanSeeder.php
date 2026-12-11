<?php

namespace Database\Seeders;

use App\Models\Profession;
use App\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

class SubscriptionPlanSeeder extends Seeder
{
    /**
     * Seed the professional subscription plans.
     */
    public function run(): void
    {
        $plans = [
            [
                'name' => 'Découverte',
                'description' => 'Pour découvrir la plateforme sans engagement.',
                'price_month' => 0,
                'price_3_months' => 0,
                'price_year' => 0,
                'features' => [
                    'Profil professionnel public',
                    '3 réponses aux demandes par mois',
                    'Visibilité standard',
                    'Configuration des prestations',
                    'Configuration des zones d\'intervention',
                    'Notifications des demandes',
                ],
                'is_active' => true,
                'sort_order' => 0,
                'profession_id' => Profession::where('name', 'Médecin généraliste')->value('id'),
            ],
            [
                'name' => 'Essentiel',
                'description' => 'Pour les professionnels souhaitant développer leur activité.',
                'price_month' => 99,
                'price_3_months' => 269,
                'price_year' => 999,
                'features' => [
                    'Toutes les fonctionnalités Découverte',
                    '20 réponses aux demandes par mois',
                    'Contact patient après consentement',
                    'Notifications instantanées',
                    'Historique des demandes',
                    'Tableau de bord d\'activité',
                ],
                'is_active' => true,
                'sort_order' => 1,
                'profession_id' => Profession::where('name', 'Pédiatre')->value('id'),
            ],
            [
                'name' => 'Professionnel',
                'description' => 'Pour les professionnels souhaitant maximiser leurs opportunités.',
                'price_month' => 199,
                'price_3_months' => 549,
                'price_year' => 1990,
                'features' => [
                    'Toutes les fonctionnalités Essentiel',
                    'Réponses aux demandes illimitées',
                    'Visibilité renforcée du profil',
                    'Gestion des disponibilités',
                    'Gestion des rendez-vous',
                    'Statistiques avancées',
                    'Assistance prioritaire',
                ],
                'is_active' => true,
                'sort_order' => 2,
                'profession_id' => Profession::where('name', 'Sage-femme')->value('id'),
            ],
        ];

        foreach ($plans as $plan) {
            SubscriptionPlan::updateOrCreate(
                ['name' => $plan['name']],
                $plan
            );
        }
    }
}
