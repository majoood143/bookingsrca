# Selling a service to someone who already has a ticket

**Status:** approved in chat, 2026-12-26.

**Why.** A visitor inside the festival decides to see the circus. A service could only be sold together with an entry ticket, so they would have to pay for entry again.

**What staff can do.** On the access point screen, "Already has a ticket": scan the ticket (or type its number, or the booking reference), pick services, take cash / Visa / split. The customer shows the same QR at the service.

**Rules**
- The sale is its own booking with `parent_booking_id`, `quantity` 0 and no attendees. It takes no place and adds no visitor; its money belongs to whoever took it, at their access point.
- Works for tickets sold anywhere. The ticket must be confirmed, for today, and for a published event this access point sells. No time rentals.
- At most one of each service per entry ticket, counting what the booking and its later sales already have.
- The service's stock limit holds, and cannot be oversold here.
- The same submission sent twice is one sale; a changed price refuses it.
- A booking with live later sales cannot be cancelled or refunded: those come first. Refunding a later sale leaves entry alone.
- Moving a booking to another day moves its later sales.
- Checked-in bookings count as sold, for places, ticket types and services (they did not: the admin "Check in" button freed them).

**Approaches.** Editing the original booking was rejected: the money would count for the original gate, and refunds cover a whole booking. A free "service only" ticket was rejected: its QR would open the main gate.

**Not included.** Buying it online from the ticket, finding a customer by phone number, selling for another day.
