# Permissions

The migrations register the manager permissions `afina_view`, `afina_manage`, `afina_documents_view`,
`afina_refund`, `afina_capture`, `afina_advice_answer` and `afina_release` in an `aFina` group. The Administrator role gets view, manage and documents.
`afina_documents_view` downloads the files of legal documents and shows their recipients; viewing alone lists
documents without them. It also shows the personal values of a [difference to the accounting system](reconciliation.md#who-sees-and-decides-what)
on request. A review action may need a permission of its own besides manage. Refund and capture are not part of manage and are not assigned to any role by default.
`afina_refund` is also needed to [decide about the corrections of a document](legal-documents.md#decisions-by-hand) (what settled a
credit note, that one was issued by hand, that none is due), though none of that moves money; `afina_view` shows them.
`afina_release` lets a person send an adjustment that an agent decided [before its hold ends](accounting-periods.md#decided-by-agents),
together with `afina_manage`. No role gets it by default. Undoing the adjustment needs `afina_manage` only, and an agent is
refused also when its account has the permission.
`afina_advice_answer` is for the manager account of an accountant: it reads and answers only the
[questions shared with that account](setup-checks.md#asking-an-accountant), reads and approves the
[settings profiles](setting-profiles.md#who-may-do-what) that name that account as reviewer, and grants nothing else of aFina; it reads no
[decision evidence](decision-evidence.md#who-may-do-what). No role gets
it by default, and managing aFina does not include it. The screen where the accountant answers is not there yet. A refund from the sCommerce order screen needs both sCommerce's
`scommerce_payment_refund` and `afina_refund`.

## Video

Clips on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, listed in [Videos](videos.md):

- [The shop manager](videos.md#the-shop-manager)
- [Role permissions](videos.md#role-permissions)
