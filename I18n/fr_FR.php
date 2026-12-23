<?php

declare(strict_types=1);

return [
    'Allowed IPs in test mode' => 'Adresses IP autorisées en mode test',
    'Blowfish encryption key' => 'Clé de cryptage Blowfish',
    'HMAC key' => 'Clé HMAC',
    'If checked, Axcepta request content will be logged in Thelia log file. Warning, this data may contain confidential information' => 'Si cette case est cochée, le contenu des notifications reçues d\'Axcepta sera loggé dans le fichier de log de Thelia. Attention, ces données peuvent contenir des infos confidentielles.',
    'If checked, the order confirmation message is sent to the customer only when the payment is successful. The order notification is always sent to the shop administrator' => 'Si cette case est cochée, le mail de confirmation de commande sera envoyé au client seulement si son paiement est validé.',
    'List of IP addresses allowed to use this payment on the front-office when in test mode (your current IP is %ip). One address per line' => 'Liste des adresses IP qui pourront choisir ce module de paiement en front-office pendant la phase de test (votre IP est %ip). Une adresse par ligne.',
    'Log Axcepta request content (for debug purposes only)' => 'Logger le contenu des notification Axcepta (à des fins de débug uniquement)',
    'Maximum order total' => 'Montant maximum de commande',
    'Maximum order total in the default currency for which this payment method is available. Enter 0 for no maximum' => 'Montant maximum dans la devise par défaut pour proposer ce moyen de paiement. Laisser 0 pour ne pas fixer de maximum',
    'Merchant ID' => 'Id du commerçant',
    'Minimum order total' => 'Montant minimum de commande',
    'Minimum order total in the default currency for which this payment method is available. Enter 0 for no minimum' => 'Montant minimum dans la devise par défaut pour proposer ce moyen de paiement. Laisser 0 pour ne pas fixer de minimum',
    'Send order confirmation on payment success' => 'Confirmation de commande si le paiement réussit',
    'Active payment feature' => 'Fonctionnalité de paiement active',
    'Unique payment' => 'Paiement unique',
    'Fixed amount subscription' => 'Abonnement à montant fixe',
    'Variable amount subscription' => 'Abonnement à montant variable',
    'Failed to find order for transaction ID %id' => 'Commande introuvable pour la transaction %id',
    'Axepta confirmed a payment (transaction %id) that was not applied to this order. Check it with the bank.' => 'Axepta a confirmé un paiement (transaction %id) qui n\'a pas été appliqué à cette commande. Vérifiez-le auprès de la banque.',
    'Configuration saved' => 'Configuration enregistrée',
    'Leave empty to keep the stored key' => 'Laisser vide pour garder la clé enregistrée',
    'Your payment could not be confirmed. Please contact us before paying again.' => 'Votre paiement n\'a pas pu être confirmé. Contactez-nous avant de payer à nouveau.',
    'Axepta configuration' => 'Configuration d\'Axepta',
    'Your payment is being processed by the bank. Please do not pay again.' => 'Votre paiement est en cours de traitement par la banque. Ne payez pas une seconde fois.',
    'This order no longer awaits a payment. Please contact us.' => 'Cette commande n\'attend plus de paiement. Contactez-nous.',
    'Order %ref must be an unpaid Axepta order of the customer of the original order.' => 'La commande %ref doit être une commande Axepta impayée du client de la commande d\'origine.',
];
