# Auxoraship panel guide

रोज़ के काम का छोटा guide। Button और page के नाम वैसे ही English में लिखे हैं जैसे panel में दिखते हैं।

## पहली बार setup

1. **Warehouse, New warehouse:** जहाँ से parcel जाता है, उसका पूरा address और phone।
2. **Inventory, Products:** हर SKU का weight और size भरें। गलत weight से courier बाद में extra charge लगाता है।
3. **Settings, API and connections:** store, courier, SMS, WhatsApp, email और अपनी API, सब यहीं से जुड़ते हैं। नीचे "एक click में connect" देखें।
4. **Settings, Company:** GSTIN और legal name। Invoice के लिए ज़रूरी है।
5. **Settings, Shipping:** default box, label का paper size, और courier चुनने में price, speed, delivery record, RTO का वज़न।
6. **Team, Invite:** staff को role के साथ बुलाएँ। Packing वाले को Warehouse role दें, उसे पैसों का हिसाब नहीं दिखेगा।

Courier key आने तक **Test courier** से पूरा काम सीख सकते हैं। उसके हर parcel पर TEST लिखा रहता है और वह असली हिसाब में नहीं गिना जाता।

## एक click में connect

सब कुछ **Settings, API and connections** में है। हर card पर लिखा है कि वह कैसे जुड़ता है:

- **One click:** Connect दबाएँ, company की अपनी site पर login करके Allow दबाएँ। कोई key copy नहीं करनी। यह तरीका WooCommerce, Shopify, Amazon marketplace, Amazon Shipping, Flipkart, Wix और BigCommerce में है।
- **Paste the key once:** Connect दबाएँ, courier या service की key एक बार paste करें। Panel उसी समय असली call से जाँचता है। Delhivery, Shadowfax, Ekart, FedEx, DHL, Aramex, Magento, PrestaShop, OpenCart, MSG91, WhatsApp, ClearTax, SFTP और email ऐसे जुड़ते हैं, क्योंकि ये कंपनियाँ login वाला तरीका नहीं देतीं या Auxoraship में अभी वह बना नहीं है।
- **Not possible yet:** Card के नीचे वजह लिखी है।

WooCommerce का one click server पर https लगते ही चलता है। बाकी छह के लिए Auxoraship को उस कंपनी में एक बार अपना app register करना है और उसकी ID **Platform, One-click setup** में डालनी है। यह सिर्फ platform admin करता है। तब तक वही stores key से जुड़ते हैं।

Login खत्म हो जाए तो account खोलकर **Connect again** दबाएँ। Orders और settings वैसे ही रहते हैं।

## रोज़ का काम

1. **Orders, Ready:** orders चुनें, **Assign courier** दबाएँ, courier चुनें या **Automatic** रहने दें। एक order के लिए उसी line का **Assign** दबाकर prices भी देख सकते हैं। Weight और box उसी line में दिखता है, उस पर दबाकर बदलें; कई orders के लिए **Set weight and box**। **Download labels** और **Cancel courier** भी चुने हुए सब orders पर एक साथ चलते हैं। ऊपर **Auto assign** चालू करने पर नए orders को courier अपने आप मिलता है।
2. **Shipments:** चुनकर **Print labels**, फिर **Ask for pickup** और **Make manifest**।
3. **Pack station:** पहले box का label scan करें, फिर products। गलत product पर लाल message आता है। फिर **Hand to the courier** में scan करें।
4. **NDR:** delivery नहीं हुई तो **Answer by** समय से पहले जवाब दें: Deliver again, Correct the address, या Send it back।
5. **RTO:** parcel वापस आए तो **Check in** करें, तभी stock सही रहेगा।

## COD order पहले पक्का करना

1. **Settings, Shipping, Ask the buyer to confirm cash orders:** हर COD order के लिए या सिर्फ ज़्यादा RTO risk वाले के लिए चालू करें। यह शुरू में बंद रहता है।
2. खरीदार को email, SMS या WhatsApp पर link जाता है। वह **Yes, send it** या **No, cancel the order** दबाता है। जवाब आने तक order **On hold** रहता है।
3. Message न जा पाए तो order खोलकर **Copy the link** से खुद भेजें, या phone करके **Buyer said yes on the phone** दबाएँ।
4. समय पर जवाब न आए तो order रुका रहता है और team को खबर मिलती है। चाहें तो इसे अपने आप cancel होने पर set करें।

## Status का मतलब

| दिखता है | मतलब | क्या करें |
|---|---|---|
| Booked | Courier ने AWB दे दिया | Label print करें |
| Booking failed | Courier ने मना किया, कारण साथ में है | ठीक करके **Try again** |
| Check with the courier | Courier का साफ जवाब नहीं आया | **Ask the courier again**। Panel खुद दोबारा book नहीं करता, ताकि दो charge न लगें |
| To correct | Address या phone अधूरा है | Order खोलकर **Edit** |
| On hold | Order रुका हुआ है | कारण देखें, फिर **Release** |

## पैसे

- **COD, Import a COD payment:** courier की payment file डालें। हर AWB अपने आप मिलाया जाता है और कम आया पैसा अलग दिखता है। पैसा bank में आने पर **Money received**।
- **Finance, Courier bills:** courier का bill डालें। जो line booking के समय की price से अलग है, वह **To check** में आती है।
- **Finance, Weight differences:** courier ने ज़्यादा weight लगाया हो तो **Dispute** करें और photo जोड़ें। Claim courier को आपको ही भेजना है।
- **Reconciliation:** COD, shipping cost, wallet, orders या tracking का मिलान।
- Ledger की entry बदली या मिटाई नहीं जा सकती। गलती हो तो उलटी entry बनती है।

## अपने आप होने वाले काम

**Automation** में तैयार ideas हैं, जैसे बड़े COD order रोकना या सही order अपने आप book करना। नया rule तब तक draft रहता है जब तक आप **Switch on** न करें। **What ran** में हर rule का नतीजा दिखता है।

**AI analytics** में सवाल लिखें, जैसे "आज के ऑर्डर" या "RTO rate by courier last 30 days"। जवाब आपके ही records से गिना जाता है। Risk score सिर्फ सलाह है।

## विदेश भेजना

1. **Settings, Company, Parcels to other countries:** IEC और LUT number भरें। Duty कौन देगा, यह भी चुनें: खरीदार (DAP) या आप (DDP)।
2. **Inventory, Products:** हर product में HSN code, Made in और customs के लिए सीधा English नाम भरें।
3. FedEx, DHL या Aramex जोड़ें। Aramex की price के लिए अपनी **rate card** डालें।
4. Order prepaid होना चाहिए, और एक shipment में एक ही box। Label के साथ customs के papers भी बनते हैं।

DHL और Aramex में booking को panel से cancel नहीं कर सकते, उनकी अपनी site या office से करना होगा।

## खरीदार को SMS और WhatsApp

**Settings, API and connections** में MSG91, WhatsApp या अपना email (Gmail, Zoho वगैरह) जोड़ें, फिर **Settings, Messages to buyers** में हर मौके का मंज़ूर हुआ template चुनें। बिना मंज़ूरी वाला text नहीं जाता।

## E-invoice और SFTP

- **ClearTax** जोड़ने पर business खरीदार और विदेश के invoice पर IRN और QR code आता है। Business खरीदार का GSTIN order में भरें।
- **SFTP folder** जोड़ने पर order, product या stock की file हर 5 मिनट में अपने आप पढ़ी जाती है।

## Server की सेहत

**Platform, Server health** में दिखता है कि background worker, disk और backup ठीक हैं या नहीं। वहीं अपना email या chat webhook लिखें, गड़बड़ होने पर खबर मिलेगी। Server पूरा बंद हो जाए तो वह खुद खबर नहीं दे सकता, इसलिए किसी बाहर की uptime service का ping address भी डालें।

## सुरक्षा

- **Security** में two-step sign-in चालू करें और recovery codes संभालकर रखें।
- किसी ने काम छोड़ा तो **Team, Edit, No access**।
- API key सिर्फ एक बार दिखती है। लीक हो जाए तो तुरंत **Delete** करें।
