# Share booking link at the access point

**Approved 2026-12-25.** Staff at a gate give a customer the event's public booking page, so they can book and pay on their own phone.

- **Share booking link** shows on the selling screen once an event is chosen, only while that event has a time with places on sale online (channel, cutoff and capacity all count).
- The panel has a QR code, the link with a Copy button, and a phone field with Send. Send shows only when WhatsApp or SMS can send now (`CustomerMessenger::canSend()`).
- It says that the link does not hold a place. Nothing is booked, and the sale never enters the staff member's cash or Visa totals.
- Sends are limited: 3 per phone number and 30 per staff member in 10 minutes. Each is logged as `booking_link` in the message log.
- Choosing another event closes the panel; the next customer never sees the last one's number.

**Approaches:** QR + send + copy on the selling screen (picked: no typing needed, reuses the QR and messaging code); an unpaid order the customer pays online (holds places for people who may never pay, much larger); printed QR posters (cannot send to a phone).

**Out of scope:** email, private events, tracking which bookings came from a shared link.
