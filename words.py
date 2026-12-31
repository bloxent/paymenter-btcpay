"""words.py: writes BloxentBtcpay/lang from one table. Order: en, ar, de, es, fr, ru, zh."""
import os
L = ['en', 'ar', 'de', 'es', 'fr', 'ru', 'zh']
W = {
'bill': ('Bill :number', 'الفاتورة :number', 'Rechnung :number', 'Factura :number', 'Facture :number', 'Счёт :number', '账单 :number'),
'refund': ('Refund for bill :number', 'استرداد مبلغ الفاتورة :number', 'Rückzahlung zu Rechnung :number', 'Reembolso de la factura :number', 'Remboursement de la facture :number', 'Возврат по счёту :number', '账单 :number 退款'),
'silent': ('This way to pay is not available right now. Please try again in a few minutes or choose another one.', 'طريقة الدفع هذه غير متاحة الآن. حاول بعد بضع دقائق أو اختر طريقة أخرى.', 'Dieser Zahlungsweg ist gerade nicht erreichbar. Versuch es in ein paar Minuten noch einmal oder nimm einen anderen.', 'Esta forma de pago no está disponible ahora. Inténtalo en unos minutos o elige otra.', 'Ce moyen de paiement n’est pas disponible pour le moment. Réessaie dans quelques minutes ou choisis-en un autre.', 'Этот способ оплаты сейчас недоступен. Попробуйте через несколько минут или выберите другой.', '此支付方式暂时不可用，请几分钟后再试或选择其他方式。'),
}
here = os.path.dirname(os.path.abspath(__file__)) + '/BloxentBtcpay/lang/'
for at, l in enumerate(L):
    os.makedirs(here + l, exist_ok=True)
    lines = [f"    '{key}' => '{said[at]}'," for key, said in W.items() if len(said) == 7 and "'" not in said[at]]
    assert len(lines) == len(W), l
    open(here + l + '/t.php', 'w', encoding='utf8', newline='\n').write("<?php\n\nreturn [\n" + '\n'.join(lines) + "\n];\n")
print(len(W), 'words')
