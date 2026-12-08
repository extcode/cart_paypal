.. include:: ../../Includes.rst.txt

9.2 Changes
===========

**Table of contents**

.. contents::
   :local:
   :depth: 1

9.2.0
-----

Compatibility
~~~~~~~~~~~~~

*  extcode/cart ^12.9 (was ^12.7)

Features
~~~~~~~~

*  Refunds of orders paid with PayPal are paid back via PayPal from the order
   view of the backend module, see :ref:`refunds`. Refunds made in the PayPal
   dashboard are stored in cart via the new webhook event
   `PAYMENT.CAPTURE.REFUNDED`; add it to the webhook of the PayPal app.
   (`#39 <https://github.com/extcode/cart_paypal/issues/39>`__)
