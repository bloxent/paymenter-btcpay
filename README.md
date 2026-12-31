# BTCPay for Paymenter

Bitcoin and Lightning for the bills of your shop, over your own BTCPay Server. The money goes straight to your wallet. By Bloxent, part of Zrzur.

<!-- cover -->
![BTCPay for Paymenter: bitcoin, straight into your own wallet](art/cover.png)
<!-- /cover -->

- **Connect with one button.** You type the address of your BTCPay Server, sign in there, choose the store and allow it. The key, the number of the store and the messages set themselves up.
- **Paid means paid.** A message from outside is only a reason to ask. What counts is what your own BTCPay Server answers: the same store, the same number, the same amount.
- **Every payment counts once**, however often the message comes or the page is loaded again.
- **No message arrives?** Every minute the shop looks by itself. Paid after the time was over is found too, for two days.
- **Too little or too late** waits for you with the reason beside it. You press *Count it*, and a part pays a part of the bill.
- **Refunds** from the bill in the admin area. The customer gets a letter with a page of your BTCPay Server and says there where the money should go.
- You choose how many confirmations a payment needs, for which money, and from which amount on.
- No name and no address of your customers goes to BTCPay, only the number of the bill.
- Seven languages.

<!-- pictures -->
## In pictures

### Every payment with its state

Bills paid with Bitcoin over your own BTCPay Server.

![The list of payments](art/page.webp)

### Connect without copying keys

Type the address of your BTCPay Server and agree there. The shop gets only the rights it needs.

![The dialog to connect a BTCPay Server](art/connect.webp)

<!-- /pictures -->

## Put it in

<!-- way -->
The short way is one press on our page [Bloxent](https://github.com/bloxent/paymenter-bloxent), or `blx shop install btcpay` on the command line. By hand:
<!-- /way -->

1. Unpack the file into `extensions/Gateways/BloxentBtcpay`.
2. In the admin menu under *Gateways* make a new one of the kind **BloxentBtcpay** and put in the address of your server. It has to begin with `https`.
3. Under *Administration, BTCPay* press **Connect BTCPay**.

Your shop needs an address that BTCPay can reach. If it has none, or the key may not set up messages, everything works too, up to a minute later.

## Tried, and not tried

This version is **0.9.0 because no real Bitcoin was sent with it yet.** It was built from the official description of BTCPay Server 2.5 and tried against a pretended one: more than a hundred checks, among them false messages, false amounts, another store, silence, and two presses at once. It becomes 1.0.0 after real payments. Begin with a small bill.

Not in it: paying a bill by itself every month. Bitcoin cannot be taken from a wallet, the customer sends it.

## Test it

`tests/run.sh <container>` runs all checks in a local Paymenter and undoes everything. Never on a shop with customers.
