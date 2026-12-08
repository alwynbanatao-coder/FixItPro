-- ============================================================
-- FixItPro Migration: Retire Legacy trusted_devices Table
-- Phase: Post-Audit Hardening / Schema Optimization
--
-- Context:
-- Verified customer/worker logins use direct password authentication,
-- administrator logins use mandatory email OTP, and registration uses
-- email verification OTP. No active sign-in or session flow issues,
-- validates, or stores trusted-device tokens.
--
-- Safety:
-- 1. Table must have no incoming foreign key dependencies.
-- 2. Target table must be empty or safe to drop.
-- 3. Canonical installer (db/install.sql) updated in coordination.
-- ============================================================

DROP TABLE IF EXISTS `trusted_devices`;

