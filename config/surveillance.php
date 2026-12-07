<?php

/**
 * Surveillance des flux — seuils de détection.
 *
 * Rassemblés ici plutôt que dispersés dans la commande, pour deux raisons :
 * ce sont les nombres qu'on ajustera après les premières semaines
 * d'observation, et chacun décide de ce qu'on signale ou qu'on laisse passer.
 *
 * ── Pourquoi des seuils ABSOLUS et non statistiques ──────────────────────────
 *
 * Un détecteur d'anomalie digne de ce nom compare à une base de référence.
 * Tonji n'en a pas : 81 cotisations réussies en production au 2026-12-07, de
 * 100 à quelques milliers de francs. Calculer un écart-type là-dessus
 * produirait des alertes sur du bruit et donnerait une fausse impression de
 * rigueur. On pose donc des seuils absolus, ancrés sur les plafonds opérateur
 * qui existent déjà, et on les révisera quand il y aura de quoi mesurer.
 *
 * ── Les ancres ───────────────────────────────────────────────────────────────
 *
 * `airtel.plafond_par_envoi` (500 000) et `airtel.plafond_journalier`
 * (2 500 000) ne sont pas des nombres choisis ici : ce sont les limites
 * réellement appliquées aux transactions. Les seuils s'y accrochent, de sorte
 * qu'un changement de plafond déplace la surveillance avec lui au lieu de la
 * laisser en arrière.
 */
return [

    // ── 1. Volume anormal ───────────────────────────────────────────────────
    //
    // Deux angles distincts, et c'est volontaire.
    //
    // Le volume par UTILISATEUR se compte sur `user_id`, pas sur le numéro :
    // un numéro seul ne peut pas dépasser son propre plafond journalier
    // opérateur, donc le surveiller ne dirait rien. Un même compte qui paie
    // depuis plusieurs numéros, si.
    'volume' => [
        // Fenêtre d'observation, en heures.
        'fenetre_h' => (int) env('SURVEILLANCE_VOLUME_FENETRE_H', 24),

        // Cumul cotisé par un même compte sur la fenêtre. Défaut : le plafond
        // journalier opérateur — au-delà, c'est qu'il a été contourné.
        'par_payeur' => (int) env(
            'SURVEILLANCE_VOLUME_PAYEUR',
            (int) env('AIRTEL_PLAFOND_JOUR', 2_500_000),
        ),

        // Cumul encaissé par une même collecte sur la fenêtre. Plus bas que le
        // précédent : une collecte réunit plusieurs cotisants, donc atteindre
        // ce montant en un jour est plausible — mais mérite un œil.
        'par_collecte' => (int) env('SURVEILLANCE_VOLUME_COLLECTE', 2_000_000),
    ],

    // ── 2. Cotisations fractionnées ─────────────────────────────────────────
    //
    // Le découpage d'un gros montant en plusieurs petits pour passer sous un
    // plafond. Deux signatures, de gravité différente.
    'fractionnement' => [
        // Fenêtre glissante, en minutes.
        'fenetre_min' => (int) env('SURVEILLANCE_FRACT_FENETRE_MIN', 60),

        // Signature FAIBLE : beaucoup de cotisations rapprochées du même
        // numéro vers la même collecte. Peut être un automate, un doigt
        // nerveux, ou un découpage. On signale sans accuser.
        'nombre' => (int) env('SURVEILLANCE_FRACT_NOMBRE', 5),

        // Signature FORTE : un cumul qui dépasse le plafond PAR TRANSACTION
        // alors qu'aucune transaction ne l'atteint. C'est la définition même
        // du contournement : le plafond n'a pas été franchi, il a été
        // contourné. Défaut : le plafond réellement appliqué.
        'nombre_fort' => (int) env('SURVEILLANCE_FRACT_NOMBRE_FORT', 3),
        'cumul_fort'  => (int) env(
            'SURVEILLANCE_FRACT_CUMUL_FORT',
            (int) env('AIRTEL_PLAFOND_ENVOI', 500_000),
        ),
    ],

    // ── 3. Entrée massive suivie d'une sortie immédiate ─────────────────────
    //
    // L'argent entre et ressort aussitôt. C'est le motif le plus signalant
    // d'un compte utilisé comme tuyau : la collecte ne sert pas à collecter,
    // elle sert à faire transiter.
    //
    // Attention : ce motif est AUSSI celui d'une cagnotte parfaitement
    // honnête qui atteint son objectif et se reverse. D'où la condition de
    // montant — on ne regarde que les sommes qui comptent — et le fait que ce
    // soit un signalement à examiner, jamais un blocage.
    'entree_sortie' => [
        // Fenêtre regardée AVANT le reversement, en heures.
        'fenetre_h' => (int) env('SURVEILLANCE_ES_FENETRE_H', 24),

        // Montant minimum entré sur la fenêtre pour que le motif compte.
        // Défaut : le plafond par transaction.
        'entree_min' => (int) env(
            'SURVEILLANCE_ES_ENTREE_MIN',
            (int) env('AIRTEL_PLAFOND_ENVOI', 500_000),
        ),

        // Part de l'entrée qui doit ressortir pour qu'on parle de transit.
        // 0.8 = quatre cinquièmes de ce qui vient d'entrer repart aussitôt.
        'part_sortie' => (float) env('SURVEILLANCE_ES_PART_SORTIE', 0.8),
    ],

    // Fenêtre balayée par défaut, en jours. Un jour pour le passage planifié ;
    // `--jours=` permet de remonter plus loin à la main, pour un contrôle
    // rétrospectif ou une demande d'Airtel portant sur une période donnée.
    'jours_par_defaut' => (int) env('SURVEILLANCE_JOURS', 1),
];
