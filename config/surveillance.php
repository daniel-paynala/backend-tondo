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

    // ── 4. Décaissements en chaîne ──────────────────────────────────────────
    //
    // Plusieurs reversements successifs sur une même collecte.
    //
    // ⚠️ L'ÉCART MINIMUM EST LA CLÉ DE CE MOTIF. Au-delà du plafond par envoi,
    // le système découpe LUI-MÊME un reversement en plusieurs envois (cf.
    // `AirtelFeesCalculator::plan()` et `cagnottes.nombre_splits`), et ces
    // envois-là partent d'un bloc, en quelques secondes. Sans l'écart minimum
    // on signalerait le fonctionnement normal du produit à chaque gros
    // reversement. Ce qu'on cherche, c'est une SUITE de retraits décidés
    // séparément.
    'chaine' => [
        'fenetre_h' => (int) env('SURVEILLANCE_CHAINE_FENETRE_H', 24),
        'nombre'    => (int) env('SURVEILLANCE_CHAINE_NOMBRE', 3),
        'ecart_min' => (int) env('SURVEILLANCE_CHAINE_ECART_MIN', 15),
    ],

    // ── 5. Retraits élevés récurrents ───────────────────────────────────────
    //
    // Un même numéro bénéficiaire qui encaisse gros, jour après jour. Un gros
    // retrait isolé est banal — une cagnotte qui aboutit. Le même gros retrait
    // répété est un rythme, et un rythme n'est pas un événement.
    //
    // La fenêtre est en JOURS et dépasse volontairement le balayage quotidien
    // par défaut : une récurrence sur trois jours serait invisible si on ne
    // regardait qu'un jour. `--jours` ne peut qu'élargir cette fenêtre, jamais
    // la rétrécir.
    'recurrence' => [
        'fenetre_j'     => (int) env('SURVEILLANCE_RECURRENCE_FENETRE_J', 7),
        'montant_jour'  => (int) env('SURVEILLANCE_RECURRENCE_MONTANT_JOUR', 500_000),
        'jours'         => (int) env('SURVEILLANCE_RECURRENCE_JOURS', 3),
    ],

    // ── 6. Un numéro de retrait au service de plusieurs collectes ───────────
    //
    // Le numéro de retrait est IMMUABLE une fois la collecte active (RÈGLE 3).
    // Un même numéro qui encaisse pour beaucoup de collectes dit donc quelque
    // chose de durable, pas un accident de saisie.
    //
    // Un seul créateur derrière ces collectes : banal, c'est un organisateur
    // qui en gère plusieurs. Plusieurs créateurs qui encaissent tous vers le
    // même numéro : c'est le faisceau — plusieurs personnes collectent, une
    // seule touche.
    'numero_partage' => [
        'fenetre_j'  => (int) env('SURVEILLANCE_PARTAGE_FENETRE_J', 30),
        'collectes'  => (int) env('SURVEILLANCE_PARTAGE_COLLECTES', 5),
        'createurs'  => (int) env('SURVEILLANCE_PARTAGE_CREATEURS', 3),
    ],

    // ── 7. Collecte éclair ──────────────────────────────────────────────────
    //
    // Créée, remplie et vidée dans la journée. Peut être une collecte urgente
    // parfaitement honnête — un deuil, un accident — d'où la gravité faible.
    'eclair' => [
        'heures'      => (int) env('SURVEILLANCE_ECLAIR_HEURES', 24),
        'montant_min' => (int) env('SURVEILLANCE_ECLAIR_MONTANT_MIN', 500_000),
    ],

    // ── 8. Échecs de décaissement répétés ───────────────────────────────────
    //
    // Signal autant opérationnel que de sécurité : un numéro mort qu'on
    // s'obstine à servir, ou quelqu'un qui teste des numéros.
    'echecs' => [
        'fenetre_j' => (int) env('SURVEILLANCE_ECHECS_FENETRE_J', 7),
        'nombre'    => (int) env('SURVEILLANCE_ECHECS_NOMBRE', 5),
    ],

    // Faut-il écrire aux administrateurs quand il n'y a QUE des motifs
    // faibles ? Non par défaut. Versements rapprochés, collecte éclair et
    // échecs de reversement sont fréquents et bénins : en faire une alerte
    // quotidienne n'apprendrait aux admins qu'à archiver le message sans
    // l'ouvrir, et le jour où un motif sérieux tombe, il se perdrait dans le
    // bruit. Ils restent visibles dans la sortie de la commande, et le
    // courriel les liste quand il part pour un motif sérieux.
    'alerter_si_faible' => (bool) env('SURVEILLANCE_ALERTER_SI_FAIBLE', false),

    // Fenêtre balayée par défaut, en jours. Un jour pour le passage planifié ;
    // `--jours=` permet de remonter plus loin à la main, pour un contrôle
    // rétrospectif ou une demande d'Airtel portant sur une période donnée.
    //
    // Les motifs qui portent leur propre fenêtre (récurrence, numéro partagé,
    // échecs) la gardent : `--jours` ne peut qu'élargir, jamais rétrécir.
    'jours_par_defaut' => (int) env('SURVEILLANCE_JOURS', 1),
];
