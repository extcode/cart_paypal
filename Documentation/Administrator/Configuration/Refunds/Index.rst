.. include:: ../../../Includes.rst.txt

.. _refunds:

=======
Refunds
=======

Refunds of orders paid with PayPal are paid back via PayPal. This needs the
fulfillment of cart (feature toggle ``cart.orderFulfillment``, see the
documentation of cart, "Refunds via payment providers").

Refund from the backend
=======================

An order paid with PayPal offers "Refund via PayPal" in the form of a new
refund, and each pending refund without transaction ID has a button "Refund
via PayPal". The gross of the refund is paid back via the capture of the
order; the credit note number is passed as invoice ID and the note of the
refund as note to the customer.

*  If PayPal completes the refund, the refund is ``refunded`` with the id of
   the PayPal refund as transaction ID.
*  If PayPal accepts it but completes it later, the refund stays ``pending``
   until the webhook ``PAYMENT.CAPTURE.REFUNDED`` confirms it.
*  If PayPal refuses it, e.g. because the balance is too low, the refund stays
   ``pending`` with the reason in the order history and can be executed again.
*  If PayPal does not answer, e.g. after a timeout, executing the refund again
   sends the same request: PayPal answers with the result of the first one,
   the money is not paid back twice.

The backend uses the credentials of the site of the storage page of the
orders.

Refund in the PayPal dashboard
==============================

A refund made in the PayPal dashboard is reported by the webhook
``PAYMENT.CAPTURE.REFUNDED`` (see :ref:`webhook`) and stored as ``refunded``
refund of the order with the amount of PayPal. Refunds executed from the
backend are only confirmed, a webhook sent twice stores the refund once.
