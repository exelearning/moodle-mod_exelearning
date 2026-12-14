# How the killed mutants of an Infection JSON report (build/infection/infection.json)
# were killed: {assertion, other}.
#
# A heuristic. Infection 0.35 records no detection method, only the output of the
# PHPUnit run that killed the mutant, so this reads that text. A kill counts as an
# assertion kill only when PHPUnit reported a failure twice over: the "There was 1
# failure:" / "There were 2 failures:" heading and a "Failures: N" count in its
# summary line (the same in PHPUnit 9.6 and 11.5). Errors (a TypeError from a mutated
# signature, a protected method called from outside), crashes, timeouts and any
# output this does not recognise count as "other": never as a proven assertion.
# scripts/test-mutation-tooling.sh checks it against outputs recorded in CI.
def assertion_kill:
  (.processOutput // "") as $out
  | ($out | test("(?m)^There (was|were) [0-9]+ failures?:$"))
    and ($out | test("(?m)^Tests: [0-9]+, Assertions: [0-9]+, (.*, )?Failures: [1-9][0-9]*[,.]"));

[.killed[]? | assertion_kill]
| {assertion: map(select(.)) | length, other: map(select(not)) | length}
