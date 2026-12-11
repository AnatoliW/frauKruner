<?php

namespace App\Payment;

use App\Order;

/**
 * Eine Shop-Bestellung als Bezahlobjekt der Online-Ueberweisung.
 */
class MicropaymentOrderSubject extends MicropaymentSubject
{
    public readonly Order $order;

    /**
     * Bezahlt wird immer die Bestellung als Ganzes, nie eine einzelne Position.
     * Deshalb wird hier auf den Kopf der Bestellung normalisiert: Referenz,
     * Betrag, Zahlungsstand und Merkmal beschreiben damit garantiert dieselbe
     * Einheit, und reference() bleibt zeichengleich zu Order::orderNumber(),
     * das ebenfalls ueber mainOrder() geht.
     *
     * Ohne diese Normalisierung traegt eine Position ihren eigenen
     * Positionsbetrag als Zahlbetrag, waehrend markPaid() ueber
     * Order::markOrderAsPaid() die ganze Bestellung bezahlt meldet. Wer auf der
     * Bezahlseite die Bestellnummer im Formular gegen die einer eigenen
     * Position austauscht, bekaeme dann nur die guenstigste Position berechnet
     * und die ganze Bestellung ausgeliefert. Die Betragspruefung in
     * MicropaymentController::amountMismatch() faellt darauf herein, weil sie
     * ihren Erwartungswert aus demselben Objekt zieht und deshalb denselben zu
     * kleinen Betrag erwartet.
     */
    public function __construct(Order $order)
    {
        $this->order = $order->mainOrder();
    }

    /**
     * Loest nur Bestellkoepfe auf.
     *
     * Eine Referenz auf eine Position haben wir nie verschickt. Sie
     * stillschweigend auf den Kopf zu heben waere falsch: Die Benachrichtigung
     * nennt dann einen Betrag, der zu einer Position gehoert, und wuerde gegen
     * den Gesamtbetrag geprueft. Null fuehrt in notify() zu `Unbekannte
     * Referenz` und damit zu `status=error` - die Meldung wird erneut
     * zugestellt, statt eine zu kleine Zahlung zu buchen.
     */
    public static function findByKey(int $key): ?static
    {
        $order = Order::query()->whereNull('parent_id')->find($key);

        return $order ? new static($order) : null;
    }

    /**
     * Bewusst dasselbe Format wie bei Vorkasse (siehe pre_thank.blade.php),
     * damit Kundin, Kontoauszug und Bestellung dieselbe Kennung tragen.
     */
    public function reference(): string
    {
        return 'FK'.$this->order->created_at->year.'-'.$this->order->id;
    }

    /**
     * `total` ist der Betrag, den die Kundin im Warenkorb gesehen hat: Rabatt
     * bereits abgezogen, Versand nicht aufgeschlagen. Genau diesen Betrag nennt
     * auch die Vorkasse-Seite. Die Zahlart darf davon nicht abweichen.
     */
    public function amountInCents(): int
    {
        return (int) round(((float) $this->order->total) * 100);
    }

    /**
     * Nur die Kennung, z. B. `FK2026-12088`. Bewusst ohne Zusatztext: So steht
     * auf dem Kontoauszug genau das, wonach die Bestellung auch gesucht wird.
     */
    public function paytext(): string
    {
        return $this->reference();
    }

    public function firstName(): string
    {
        return (string) $this->order->first_name;
    }

    public function lastName(): string
    {
        return (string) $this->order->last_name;
    }

    public function email(): string
    {
        return (string) $this->order->email;
    }

    public function isPaid(): bool
    {
        return (int) $this->order->payment_status === 1;
    }

    /**
     * Eine schon abgeschlossene Vorkasse-Bestellung bleibt Vorkasse.
     *
     * Die Vorkasse-Dankeseite bietet „Andere Bezahlmethode wählen“ an. Bricht
     * die Kundin die Online-Überweisung danach ab, stand die Bestellung sonst
     * mit `online_transfer` und unbezahlt da – und damit weder in der
     * Vorkasse-Liste (nur `pre_payment`) noch in den Bestellungen (nur
     * bezahlte). Dabei hat sie die Vorkasse-Mail mit den Bankdaten und kann
     * jederzeit überweisen (FK2026-13657). Kommt das Geld doch über
     * Micropayment, setzt markPaid() die Zahlart auf `online_transfer`.
     */
    public function markRedirected(): void
    {
        if ($this->isConfirmedPrepayment()) {
            return;
        }

        $this->order->update(['payment_gateway' => MicropaymentGateway::GATEWAY]);
    }

    /**
     * Vorkasse abgeschlossen, Bankdaten verschickt: Bis das Geld tatsächlich
     * da ist, bleibt die Bestellung Vorkasse – auch wenn die Kundin
     * zwischendurch eine Online-Überweisung anfängt.
     */
    private function isConfirmedPrepayment(): bool
    {
        return $this->order->payment_gateway === 'pre_payment'
            && filled($this->order->confirmed_at);
    }

    /**
     * Zahlung angestossen, aber noch nicht bestaetigt.
     *
     * Die Bestellung ist damit verbindlich - der Gutschein gilt als genutzt, so
     * wie bei Vorkasse auch. Bestand und Mails bleiben aussen vor, bis das Geld
     * da ist.
     */
    public function markInitiated(string $transactionId): void
    {
        // Bei init/pending ist noch kein Geld da. Eine abgeschlossene
        // Vorkasse-Bestellung behält deshalb ihre Zahlart, nur die
        // Transaktionsnummer wird festgehalten – sonst verschwände sie bei
        // einem späteren Abbruch wieder aus der Vorkasse-Liste.
        if ($this->isConfirmedPrepayment()) {
            if (filled($transactionId)) {
                $this->order->update(['payment_id' => $transactionId]);
            }
        } else {
            $this->stampGateway($transactionId);
        }

        $this->order->claimConfirmation();
        $this->order->redeemCoupon();
    }

    /**
     * Die eigentliche Arbeit macht Order::markOrderAsPaid(): Status je Position
     * setzen, Bestand abbuchen, Verkaeufer-Mail je Position und eine einzige
     * Bestaetigung an den Kaeufer fuer die ganze Bestellung. Die Methode gibt
     * false zurueck, wenn keine Position mehr zu beanspruchen war - eine zweite
     * Benachrichtigung loest deshalb weder eine zweite Abbuchung noch eine
     * zweite Mail aus.
     */
    public function markPaid(string $transactionId): void
    {
        $this->stampGateway($transactionId);

        // Setzt confirmed_at beim ersten Mal. Das Ergebnis wird nicht als
        // Abbruchbedingung benutzt: Haette die Kundin die Bestellung vorher
        // schon einmal bestaetigt, duerfte der Zahlungseingang trotzdem nicht
        // verloren gehen. Die Einmaligkeit sichern markOrderAsPaid() und
        // redeemCoupon() jeweils selbst ab.
        $this->order->claimConfirmation();

        // Die Transaktionsnummer gehoert an jede Position, bevor sie bezahlt
        // gemeldet wird: Die Verkaeufer-Mail und der Beleg lesen sie.
        foreach ($this->order->childrens as $child) {
            $child->update([
                'payment_gateway' => MicropaymentGateway::GATEWAY,
                'payment_id' => filled($transactionId) ? $transactionId : $child->payment_id,
            ]);
        }

        // Setzt auch payment_status und status auf dem Kopf der Bestellung.
        $this->order->markOrderAsPaid();

        $this->order->redeemCoupon();
    }

    public function backUrl(): string
    {
        return route('payment', $this->order);
    }

    public function logContext(): array
    {
        return [
            'order_id' => $this->order->id,
            'email' => $this->order->email,
            'admin_id' => $this->order->vendor_id,
            'user_id' => $this->order->user_id,
        ];
    }

    private function stampGateway(string $transactionId): void
    {
        $this->order->update([
            'payment_gateway' => MicropaymentGateway::GATEWAY,
            'payment_id' => filled($transactionId) ? $transactionId : $this->order->payment_id,
        ]);
    }
}
