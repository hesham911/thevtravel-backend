<?php

namespace App\Exceptions\Journeys;

/**
 * The customer is accepting a price that is no longer the price.
 *
 * Its own class, and not merely a message, because this refusal needs a
 * different answer from every other one. "Your party is too large for a
 * private car" is a mistake in the request and the customer fixes it; "the
 * price moved while your form was open" is nobody's mistake and the remedy
 * is to show them the new figure and ask again. The public endpoint answers
 * 409 Conflict for this and 422 for the rest, so a frontend can tell them
 * apart without parsing a sentence.
 *
 * Raised when the quote token is missing, unreadable, older than the
 * configured window, or describes different figures from the recalculation.
 * All four get the same answer deliberately: the fix is identical, and
 * saying which one it was would only tell a prober how the token works.
 */
class StaleJourneyQuoteException extends JourneyBookingException {}
