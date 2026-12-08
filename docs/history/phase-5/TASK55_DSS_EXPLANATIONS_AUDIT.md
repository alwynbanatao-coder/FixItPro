# Task 5.5 audit — before edits

Inspected DSS response construction, raw-score ranker, existing card/popover/map rendering, preselected-worker banner, booking CSS and Task 5.4 report. Branch verified; all prior uncommitted work checkpointed outside webroot in `task55-before`.

Confirmed defects: distance chips still say “within radius”; map badges still promise instant booking; first result gets a top-match label even with non-recommendation sorts; percentages are presented as matches rather than ranking indices. Bayesian prior is insufficiently distinguished from customer review averages, and the preselected banner renders 0.0 stars for unrated workers. Missing customer coordinates silently use the existing centre reference without a corresponding explanation. Rounded contributions and raw-score near ties lack context. Popovers have no expanded/control relationship, labelled region, Escape/focus-return behavior or explicit close label. Map and preselection cannot directly open the same breakdown.

Additional confirmed transport issue: booking.js sent the city centre as if it were a supplied customer coordinate when none existed. Omit absent coordinates so the existing API centre fallback remains numerically identical but its reference explanation is truthful.

Plan: retain existing score_breakdown and popover; add plain-text explanatory metadata only, use safe escaped rendering with unavailable states, reuse one accessible disclosure path from cards/maps/banner, clarify score/rounding/distance/presence semantics, preserve visual structure. No ranker, weights, eligibility, pricing, booking or tracking changes. Fresh canonical `fixitpro_explanation55_test`, identity-guarded fixtures and no external mail.
