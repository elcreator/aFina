# Permissions

The migrations register the manager permissions `afina_view`, `afina_manage`, `afina_documents_view`,
`afina_refund` and `afina_capture` in an `aFina` group. The Administrator role gets view, manage and documents.
`afina_documents_view` downloads the files of legal documents and shows their recipients; viewing alone lists
documents without them. Refund and capture are not part of manage and are not assigned to any role by default. A refund from the sCommerce order screen needs both sCommerce's
`scommerce_payment_refund` and `afina_refund`.

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](videos.md):

- [The shop manager](videos.md#the-shop-manager)
- [Role permissions](videos.md#role-permissions)
