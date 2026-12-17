# FlexPay pour WHMCS — Mobile Money & Carte bancaire

**Catégorie :** Payment Gateway · **Développeur :** JNK · **Version :** 1.0.6

## Description

**FlexPay pour WHMCS** est un module de passerelle de paiement qui connecte votre installation WHMCS à **FlexPay (Infoset)**, l'agrégateur de paiements de la République Démocratique du Congo. Vos clients règlent leurs factures directement dans votre espace client, sans être renvoyés vers un site tiers. Ils choisissent eux-mêmes leur moyen de paiement :

- **Mobile Money** : M-Pesa (Vodacom), Orange Money, Airtel Money et Afrimoney. Le client saisit son numéro. Une demande de paiement arrive sur son téléphone, il la valide avec son code PIN, et la facture est marquée payée en quelques secondes.
- **Carte bancaire** : Visa, Mastercard et autres cartes. Le formulaire sécurisé FlexPay (3-D Secure) s'ouvre dans une fenêtre sécurisée par-dessus la facture, puis le client revient automatiquement sur celle-ci. Les données de carte ne transitent jamais par votre serveur, ce qui reste conforme à la norme PCI-DSS.

Le module a été conçu pour **automatiser entièrement l'encaissement** :

- **Confirmation automatique** : le webhook FlexPay prévient WHMCS dès qu'un paiement aboutit. Chaque notification est contre-vérifiée auprès de l'API de vérification de FlexPay avant l'enregistrement du paiement. Le module contrôle aussi le montant et la devise et bloque les doubles enregistrements.
- **Réconciliation par le cron** : si une notification se perd, le cron WHMCS interroge FlexPay et enregistre le paiement. Les demandes restées sans réponse expirent au bout de 48 h.
- **Liens de paiement « invité »** : chaque facture peut être réglée par un tiers (employeur, proche, service comptable) grâce à un lien signé et limité dans le temps, sans connexion. Ce lien est disponible sur la facture côté admin, dans les e-mails via `{$flexpay_pay_link}` et, en option, côté client.
- **Suivi côté admin** : l'historique des tentatives (moyen, opérateur, numéro de commande, statut) s'affiche sur chaque facture. Le module écrit aussi dans le journal des passerelles et le journal des modules WHMCS, avec le token masqué.
- **Multi-devises** : le module est compatible avec l'option WHMCS « Convertir en » pour facturer dans une devise et encaisser en USD ou en CDF, les deux seules devises acceptées par FlexPay.
- **Pérennité** : les adresses de l'API se modifient depuis la configuration, sans toucher au code. Le module est compatible avec WHMCS 8.x et 9.x et PHP 7.4 à 8.3.

Passerelle de paiement WHMCS pour **FlexPay (flexpay.cd)** :

- **Mobile Money** : M-Pesa, Orange Money, Airtel Money, Afrimoney. Le client saisit son numéro sur la facture et valide la demande sur son téléphone avec son code PIN.
- **Carte bancaire** : Visa, Mastercard et autres. Le formulaire sécurisé FlexPay (3-D Secure) s'ouvre **dans une fenêtre modale sur votre site**. Le client ne quitte pas la facture.
- **Choix du moyen de paiement** par le client, avec deux onglets sur la facture.
- **Lien de paiement invité** : un lien signé permet à n'importe qui de régler une facture **sans se connecter**.
- **Confirmation automatique** : le webhook FlexPay marque la facture comme payée. Le module vérifie ensuite chaque paiement auprès de l'API `/check` de FlexPay.
- **Réconciliation automatique** par le cron WHMCS. Si un webhook se perd, le paiement est quand même enregistré.

Compatibilité : **WHMCS 8.x et 9.x**, **PHP 7.4 à 8.3**.

---

## 1. Installation

Copiez le contenu du dossier à la racine de votre installation WHMCS, en respectant l'arborescence :

```
includes/hooks/flexpay.php                 ← hooks (cron, admin, e-mails)
modules/gateways/flexpay.php               ← module de passerelle
modules/gateways/callback/flexpay.php      ← webhook FlexPay
modules/gateways/flexpay/
    ajax.php        ← initiation + suivi du paiement (widget)
    pay.php         ← page de paiement invité (sans connexion)
    return.php      ← retour du formulaire carte
    lib/            ← client API FlexPay + logique métier
    assets/         ← CSS / JS du widget
```

Ensuite :

1. **Configuration → Paiements → Passerelles de paiement → Toutes les passerelles** : activez **FlexPay (Mobile Money & Carte)**.
2. Renseignez :
   | Champ | Valeur |
   |---|---|
   | Code marchand | fourni par FlexPay |
   | Token API | le token Bearer fourni par FlexPay, sans le mot « Bearer » |
   | Environnement | *Sandbox* pour les tests, *Production* ensuite |
   | Mobile Money / Carte bancaire | cochez les moyens à proposer |
   | Affichage carte | *Fenêtre sécurisée* (recommandé) ou *Redirection* |
   | Clé secrète webhook | une chaîne aléatoire longue, par exemple 40 caractères |
   | Secret des liens invités | une autre chaîne aléatoire longue |
   | **Convertir en** | **USD ou CDF** si vos clients sont facturés dans une autre devise (FlexPay accepte uniquement USD et CDF) |
3. La table `mod_flexpay_transactions` est créée automatiquement.
4. Vérifiez que le **cron WHMCS** tourne toutes les 5 minutes. La réconciliation automatique en dépend.

## 2. Webhook (callback)

Le module envoie lui-même l'URL de callback à FlexPay pour chaque transaction, via les champs `callbackUrl` et `callback_url` :

```
https://votre-whmcs.com/modules/gateways/callback/flexpay.php?k=VOTRE_CLE_WEBHOOK
```

Si FlexPay vous demande aussi une URL de notification globale dans votre espace marchand, indiquez la même URL.

**Sécurité** : le contenu du webhook n'est jamais pris tel quel. Le module :
1. vérifie la clé `k`,
2. retrouve la transaction locale par `orderNumber` ou `reference`,
3. **interroge FlexPay** (`GET /check/{orderNumber}`) pour obtenir le statut réel,
4. contrôle le montant et la devise,
5. verrouille la transaction de façon atomique pour éviter un double enregistrement, puis appelle `addInvoicePayment`.

## 3. Liens de paiement sans connexion (factures « invité »)

Il y a trois façons d'obtenir le lien :

- **Côté admin** : sur la page d'une facture impayée, un encadré **FlexPay** affiche le lien avec les boutons *Copier* et *Ouvrir*, ainsi que l'historique des tentatives de paiement.
- **Dans les e-mails** : ajoutez la variable `{$flexpay_pay_link}` dans vos modèles d'e-mail de type *Facture* (par exemple *Invoice Created*, *Invoice Payment Reminder*, *First Invoice Overdue Notice*). Exemple :
  ```
  Payez directement par Mobile Money ou carte, sans vous connecter :
  {$flexpay_pay_link}
  ```
- **Côté client** : si l'option *Partage par le client* est activée, le client peut copier depuis sa facture un lien à envoyer à un tiers, par exemple son employeur ou un proche.

Chaque lien est signé (HMAC-SHA256) et expire au bout du nombre de jours configuré (30 par défaut). Si vous changez le *Secret des liens invités*, tous les liens déjà envoyés deviennent invalides.

## 4. Parcours client

**Mobile Money**
1. Le client choisit l'onglet *Mobile Money* et saisit son numéro. Formats acceptés : `812345678`, `0812345678` ou `243812345678`.
2. FlexPay envoie une demande de paiement (push) sur son téléphone.
3. Le client valide avec son code PIN. Le widget vérifie le statut toutes les 5 secondes.
4. Dès la confirmation, la facture passe à **Payée** et la page se recharge.

**Carte**
1. Le client choisit l'onglet *Carte bancaire* et clique sur *Payer*.
2. Le formulaire sécurisé FlexPay s'ouvre dans une fenêtre modale, sur la page de la facture.
3. Après la saisie et la validation 3-D Secure, la modale se ferme et la facture est confirmée.

> **Pourquoi le formulaire carte est-il servi par FlexPay ?**
> La norme **PCI-DSS** interdit à un site marchand non certifié de recevoir des numéros de carte. FlexPay n'expose donc pas d'API qui accepte directement les numéros de carte. La page carte de FlexPay interdit en outre son affichage dans une iframe (X-Frame-Options: SAMEORIGIN). Le module l'ouvre donc dans une fenêtre sécurisée par-dessus la facture, sans quitter votre site, et détecte automatiquement la fin du paiement. Vous pouvez aussi choisir le mode *Redirection*.

## 5. Tests (sandbox)

1. Choisissez l'environnement **Sandbox** et saisissez les identifiants de test FlexPay.
2. Activez **Utilitaires → Journaux → Journal des modules** pour voir les requêtes et réponses FlexPay. Le token y est masqué.
3. Créez une facture de test en USD ou CDF, puis payez-la par Mobile Money et par carte.
4. Vérifiez **Facturation → Journal des passerelles** : vous devez voir les entrées *Success*, *Webhook Success*, etc.
5. Pour tester la réconciliation, bloquez temporairement l'URL du webhook, payez, puis lancez `php crons/cron.php`.

## 6. Statuts des transactions (`mod_flexpay_transactions`)

| Statut | Signification |
|---|---|
| `initiated` | créée localement, requête FlexPay en cours |
| `pending` | acceptée par FlexPay, en attente de validation du client |
| `processing` | verrou temporaire pendant l'enregistrement du paiement |
| `success` | payée et enregistrée dans WHMCS |
| `failed` | refusée ou annulée |
| `expired` | aucune confirmation après 48 h |
| `review` | FlexPay confirme, mais le montant ou la devise ne correspond pas. **À vérifier manuellement.** |

## 7. Maintenance

- Si FlexPay change ses URL d'API, renseignez les champs **URL API (avancé)** et **URL API carte (avancé)**. Aucune modification du code n'est nécessaire.
- Les remboursements se font depuis votre espace marchand FlexPay. FlexPay ne propose pas d'API publique de remboursement.
- Endpoints utilisés :
  - `POST https://corporateapi.flexpay.cd/api/rest/v1/paymentService` (Mobile Money, `type=1`)
  - `POST https://corporateapi.flexpay.cd/api/rest/v1/paymentService` (Carte, `type=2`, avec `approve_url`, `cancel_url` et `decline_url`)
  - `GET  https://apicheck.flexpaie.com/api/rest/v1/check/{orderNumber}` (vérification, hôte communiqué par FlexPay en 2026)
  - Sandbox : `beta-backend.flexpay.cd` et `beta-cardpayment.flexpay.cd`
  - Les anciennes adresses `backend.flexpay.cd` et `cardpayment.flexpay.cd` ne répondent plus (délai dépassé depuis décembre 2026) : si elles sont saisies dans la configuration, le module les ignore et utilise la nouvelle adresse.

## Historique

- **1.0.6** : nouvelles API FlexPay (documentation rév. 2.1 du 30/10/2026). Mobile Money et carte passent par `corporateapi.flexpay.cd/api/rest/v1/paymentService` (`type` 1 ou 2), le champ `callback_url` est envoyé, les statuts 3 (à rembourser), 4 (remboursé) et 5 (annulé) ne valident plus la facture.
