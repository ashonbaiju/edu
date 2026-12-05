"""
CLI inference script using the trained student performance model (.pkl).
Example:
  python predict.py --assignment 8.5 --exam 82 --attention 90 --attendance 92
"""
import argparse
import json
import os
import joblib
import numpy as np
import pandas as pd

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
PKL_PATH = os.path.join(BASE_DIR, "best_student_performance_model.pkl")


def predict_one(assignment, exam, attention, attendance):
    model = joblib.load(PKL_PATH)
    df = pd.DataFrame([{
        "assignment_mark_out_of_10": float(assignment),
        "exam_mark_percent": float(exam),
        "attention_score_percent": float(attention),
        "attendance_percent": float(attendance),
    }])
    pred = float(np.clip(model.predict(df)[0], 0, 100))
    if pred >= 80:
        grade = "Excellent"
    elif pred >= 60:
        grade = "Good"
    elif pred >= 40:
        grade = "Average"
    else:
        grade = "Needs Improvement"
    return {"predicted_score": round(pred, 2), "grade": grade}


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--assignment", type=float, required=True)
    parser.add_argument("--exam", type=float, required=True)
    parser.add_argument("--attention", type=float, required=True)
    parser.add_argument("--attendance", type=float, required=True)
    args = parser.parse_args()
    print(json.dumps(predict_one(args.assignment, args.exam, args.attention, args.attendance)))
